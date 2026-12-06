<?php

/*
    the project chat of the current project (sidebar: Chat), for its members: their own conversations only (plugins\ProjectChat\models\ProjectConversation); the answers are
    util\Agent's (a daemon job per message, as the person). /ProjectChat/chat/<action>:
	index        GET ?conversation=   the page: the person's conversations on the left, the conversation (the plugin's js/projectchat.js, served by script)
	view         GET ?conversation=   a conversation as the page shows it (also polled; projectchat::changed says when)
	send         POST { conversation (none: a new one), message, mode: ask | agent, context: [ { kind, id, label } ] }
	decide       POST { conversation, decisions: { call id: run | skip } }   the calls waiting for the person
	allow        POST { conversation, allow }   Allow changes (they run without asking, util\Agent::asks)
	stop         POST { conversation }
	revert       POST { conversation, checkpoint }   a workflow change put back (util\Drafts::revert)
	save_table   POST { conversation, message, part, name }   a result's table saved as a new data table of the project
	remove       POST { conversation }
	mentions     GET ?q=   the @-mention picker (util\Mentions::search)
	script       GET   the page's script
    The Assistant's settings of the account are the chat's: no chat without a provider and model (Assistant settings).
*/

namespace plugins\ProjectChat\controllers;

use plugins\ProjectChat\models\ProjectConversation;
use plugins\ProjectChat\util\Agent;

class ChatController extends \sys\SignedInController {
    public function _init() {
	parent::_init();
	$this->project = $this->currentProjectOrError();
    }

    public function index($req, $resp) {
	$list = ProjectConversation::listFor($this->account->_id, $this->project->_id, \V::app()->user->_id);
	$current = !empty($req->query['conversation']) ? $this->own($req->query['conversation'], false) : null;
	$settings = \V::app()->om->findOne('AssistantSettings', [ 'aid' => $this->account->_id ]);
	$this->render('index', [
	    'project' => $this->project,
	    'conversations' => $list,
	    'current' => $current ? $this->shown($current) : null,
	    'ready' => $settings && \util\ai\ChatLoop::isReady($settings),
	    'readsData' => \models\assistant\AssistantSettings::readsData($this->account->_id),
	    'canSettings' => \V::app()->user->can('Account::update'),
	]);
    }

    public function view($req, $resp) {
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($req->query['conversation'] ?? '')) ]);
    }

    public function send($req, $resp) {
	$body = $this->post($req);
	$text = trim((string)($body['message'] ?? ''));
	if ($text === '' || mb_strlen($text) > ProjectConversation::MAX_MESSAGE)
	    $this->fail($text === '' ? 'Write a message first.' : 'The message is too long (at most ' . ProjectConversation::MAX_MESSAGE . ' characters).', 422);
	$settings = \V::app()->om->findOne('AssistantSettings', [ 'aid' => $this->account->_id ]);
	if (!$settings || !\util\ai\ChatLoop::isReady($settings))
	    $this->fail('The chat uses the Assistant: connect to a server and choose a model in Assistant settings (Settings menu).', 400);
	$conv = !empty($body['conversation']) ? $this->own($body['conversation']) : null;
	if (!$conv) {
	    $id = ProjectConversation::start($this->account->_id, $this->project->_id, \V::app()->user->_id, $text);
	    $conv = $this->own($id);
	}
	$context = [];
	foreach(array_slice(is_array($body['context'] ?? null) ? $body['context'] : [], 0, \plugins\ProjectChat\util\Mentions::MAX_MENTIONS) as $c)
	    if (is_array($c) && isset(\plugins\ProjectChat\util\Mentions::KINDS[(string)($c['kind'] ?? '')]) && trim((string)($c['id'] ?? '')) !== '')
		$context[] = [ 'kind' => (string)$c['kind'], 'id' => mb_substr((string)$c['id'], 0, 200), 'label' => mb_substr((string)($c['label'] ?? ''), 0, 200) ];
	$m = [ 'id' => bin2hex(random_bytes(6)), 'role' => 'user', 'at' => new \MongoDB\BSON\UTCDateTime(), 'text' => $text, 'mode' => ($body['mode'] ?? '') === 'agent' ? 'agent' : 'ask',
	    'context' => $context ];
	//one request at a time: taken only while the conversation is idle
	if (!ProjectConversation::set($conv, [ 'state' => 'working', 'stop' => false, 'pending' => null, 'job' => null ], [ 'state' => [ '$in' => [ 'idle', null ] ] ]))
	    $this->fail('The chat is still answering: wait for it, or stop it.', 409);
	ProjectConversation::add($conv, $m);
	$this->queue($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($conv['_id'])) ]);
    }

    public function decide($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	if (($conv['state'] ?? '') !== 'waiting' || !is_array($conv['pending'] ?? null))
	    $this->fail('Nothing waits for your decision now.', 409);
	$given = is_array($body['decisions'] ?? null) ? $body['decisions'] : [];
	$decisions = [];
	foreach((array)$conv['pending']['asked'] as $a)
	    $decisions[(string)$a['id']] = ($given[(string)$a['id']] ?? 'skip') === 'run' ? 'run' : 'skip';
	if (!ProjectConversation::set($conv, [ 'state' => 'working', 'stop' => false, 'job' => null, 'pending.decisions' => (object)$decisions ], [ 'state' => 'waiting' ]))
	    $this->fail('Nothing waits for your decision now.', 409);
	$this->queue($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($conv['_id'])) ]);
    }

    public function allow($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	ProjectConversation::set($conv, [ 'allow_writes' => !empty($body['allow']) ]);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($conv['_id'])) ]);
    }

    //stop: the job stops at its next step; one that no longer runs (failed, the daemon restarted) leaves the conversation idle at once
    public function stop($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	if (($conv['state'] ?? 'idle') === 'idle')
	    $resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($conv) ]);
	ProjectConversation::set($conv, [ 'stop' => true ]);
	if (($conv['state'] ?? '') === 'waiting' || !$this->jobRuns($conv))
	    $this->release($conv, ($conv['state'] ?? '') === 'waiting' ? null : 'Stopped: the chat was no longer working on it.');
	Agent::changed($conv);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($conv['_id'])) ]);
    }

    public function revert($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	$cp = (string)($body['checkpoint'] ?? '');
	try {
	    [ $wf, $rev ] = \plugins\ProjectChat\util\Drafts::revert($conv, $cp, $this->project);
	} catch (\ErrorException $e) {
	    $this->fail($e->getMessage(), 409);
	}
	//the cards of that change marked; the draft as the model last knew it is no longer
	$fields = [ 'seen.' . (string)$wf->_id => $rev ];
	foreach((array)$conv['messages'] as $m) {
	    $changed = false;
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (($p['type'] ?? '') === 'diff' && (string)($p['checkpoint'] ?? '') === $cp) {
		    $m['parts'][$i]['reverted'] = true;
		    $changed = true;
		}
	    if ($changed)
		ProjectConversation::replace($conv, $m);
	}
	ProjectConversation::set($conv, $fields);
	$resp->sendJSON([ 'ok' => true, 'conversation' => $this->shown($this->own($conv['_id'])) ]);
    }

    public function save_table($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	$table = null;
	foreach((array)$conv['messages'] as $m)
	    if ((string)($m['id'] ?? '') === (string)($body['message'] ?? ''))
		$table = $m['parts'][(int)($body['part'] ?? -1)]['table'] ?? null;
	if (!is_array($table) || !$table['columns'])
	    $this->fail('This result has no table.', 404);
	$name = trim((string)($body['name'] ?? ''));
	try {
	    $result = \plugins\ProjectChat\util\Tables::save($name, $table, $this->project);
	} catch (\ErrorException $e) {
	    $this->fail($e->getMessage(), 422);
	}
	$resp->sendJSON([ 'ok' => true ] + $result);
    }

    public function remove($req, $resp) {
	$body = $this->post($req);
	$conv = $this->own($body['conversation'] ?? '');
	if (($conv['state'] ?? '') === 'working' && $this->jobRuns($conv))
	    $this->fail('The chat is still answering: stop it first.', 409);
	ProjectConversation::remove($conv);
	$resp->sendJSON([ 'ok' => true ]);
    }

    public function mentions($req, $resp) {
	$resp->sendJSON([ 'ok' => true, 'items' => \plugins\ProjectChat\util\Mentions::search($this->project, mb_substr((string)($req->query['q'] ?? ''), 0, 100)) ]);
    }

    public function script($req, $resp) {
	$file = dirname(__DIR__) . '/js/projectchat.js';
	$etag = '"' . md5_file($file) . '"';
	$resp->addHeader('Content-Type', 'application/javascript; charset=utf-8');
	$resp->addHeader('Cache-Control', 'private, max-age=86400');
	$resp->addHeader('ETag', $etag);
	if (trim((string)($req->headers['if-none-match'] ?? '')) === $etag)
	    $resp->status = 304;
	else
	    $resp->write(file_get_contents($file), true);
	\V::app()->end();
    }

    // ------------------------------------------------------------------------------------

    //the body of a POST (JSON)
    private function post($req) {
	if (!$req->is('post'))
	    \V::app()->error(405, 'Method not allowed');
	return is_array($req->data) ? $req->data : [];
    }

    private function fail($message, $status) {
	\V::app()->response->sendJSON([ 'ok' => false, 'error' => $message ], true, $status);
    }

    //the person's conversation $id in the current project; none: 404 ($orFail false: null)
    private function own($id, $orFail = true) {
	$conv = ProjectConversation::read((string)$id, $this->account->_id, $this->project->_id, \V::app()->user->_id);
	if (!$conv && $orFail)
	    $this->fail('This conversation is not yours, or no longer there.', 404);
	return $conv;
    }

    //the job answering conversation $conv queued (it is `working`)
    private function queue(array $conv) {
	ProjectConversation::set($conv, [ 'job' => Agent::queue($conv) ]);
	Agent::changed($conv);
    }

    //whether the job of conversation $conv is still to run or running
    //(no job yet: being queued, it runs)
    private function jobRuns(array $conv) {
	if (empty($conv['job']))
	    return true;
	$job = \V::app()->om->findOne('Job', [ '_id' => $conv['job'] ], [ 'arrays' => true ]);
	return $job && in_array($job['state'] ?? '', [ 'new', 'run' ], true);
    }

    //conversation $conv idle again (its job gone), the calls waiting skipped; $error: said under the last answer
    private function release(array $conv, $error) {
	ProjectConversation::set($conv, [ 'state' => 'idle', 'pending' => null, 'stop' => false ]);
	$pending = $conv['pending'] ?? null;
	foreach(array_reverse((array)$conv['messages']) as $m) {
	    if (($m['role'] ?? '') !== 'assistant')
		continue;
	    foreach((array)($m['parts'] ?? []) as $i => $p)
		if (in_array($p['status'] ?? '', [ 'asked', 'running' ], true))
		    $m['parts'][$i]['status'] = 'skipped';
	    if ($error !== null)
		$m['error'] = $error;
	    ProjectConversation::replace($conv, $m);
	    return;
	}
    }

    //conversation $conv as the page shows it: { id, title, state, allow_writes, messages }; a `working` one whose job failed is released first
    private function shown(array $conv) {
	if (($conv['state'] ?? '') === 'working' && !$this->jobRuns($conv)) {
	    $this->release($conv, 'The chat stopped before it finished (its work failed): write your request again.');
	    $conv = $this->own($conv['_id']);
	}
	$messages = [];
	foreach((array)$conv['messages'] as $m) {
	    $m['at'] = \util\Format::datetime($m['at'] ?? null);
	    $messages[] = $m;
	}
	return [ 'id' => (string)$conv['_id'], 'title' => (string)($conv['title'] ?? ''), 'state' => (string)($conv['state'] ?? 'idle'), 'allow_writes' => !empty($conv['allow_writes']),
	    'messages' => $messages ];
    }
}
