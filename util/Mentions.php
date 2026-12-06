<?php

/*
    the @-mentions of the project chat: what the person points at in a message (a data table, a workflow, a knowledge base, a file, an execution, an integration or MCP server).
	search()    what the picker offers (ChatController::mentions), as the signed-in person sees it (util\mcp\ServerTools: their permissions)
	context()   what the model gets with the message (util\Agent::request): each item's essentials, so it need not look them up; an integration or MCP server is put in use
*/

namespace plugins\ProjectChat\util;

use util\mcp\ServerTools;

class Mentions {
    const KINDS = [ 'table' => 'Data table', 'workflow' => 'Workflow', 'kb' => 'Knowledge base', 'file' => 'File', 'execution' => 'Execution', 'integration' => 'Integration' ];
    //items offered per kind; the mentions of a message; the workflow steps listed
    const PER_KIND = 8;
    const MAX_MENTIONS = 10;
    const MAX_STEPS = 60;

    //the items of project $project matching $q (any part of the name, case ignored): [ { kind, id, label, sub } ]
    public static function search($project, $q) {
	$q = mb_strtolower(trim((string)$q));
	$match = fn($text) => $q === '' || str_contains(mb_strtolower((string)$text), $q);
	$items = [];
	$add = function($kind, $id, $label, $sub = '') use (&$items) {
	    if (count(array_filter($items, fn($i) => $i['kind'] === $kind)) < self::PER_KIND)
		$items[] = [ 'kind' => $kind, 'id' => (string)$id, 'label' => (string)$label, 'sub' => (string)$sub ];
	};
	$readsData = \models\assistant\AssistantSettings::readsData($project->aid);
	$safe = function($tool, $args = []) use ($project) {
	    try {
		return ServerTools::call($tool, $args, $project, true);
	    } catch (\ErrorException $e) {
		return [];
	    }
	};
	foreach((array)($safe('list_tables')['tables'] ?? []) as $t)
	    if ($match($t['name']))
		$add('table', $t['id'], $t['name'], count((array)$t['columns']) . ' columns');
	foreach((array)($safe('list_workflows')['workflows'] ?? []) as $w)
	    if ($match($w['name']))
		$add('workflow', $w['id'], $w['name'], (string)($w['status'] ?? ''));
	foreach((array)($safe('list_knowledge_bases')['knowledge_bases'] ?? []) as $k)
	    if ($match($k['name']))
		$add('kb', $k['id'], $k['name'], ((int)($k['documents'] ?? 0)) . ' documents');
	foreach((array)($safe('list_files', [ 'search' => $q, 'limit' => self::PER_KIND ])['files'] ?? []) as $f)
	    $add('file', $f['id'], $f['filename'], (string)$f['type']);
	if ($readsData) {
	    $names = [];
	    foreach(\V::app()->om->find('WfExecution', [ 'aid' => $project->aid, 'project' => $project->_id ], [ 'sort' => [ '_id' => -1 ], 'limit' => 40,
		'projection' => [ 'wf' => 1, 'state' => 1, 'start_at' => 1, 'trigger' => 1 ] ]) as $e) {
		$wf = (string)$e->wf;
		if (!array_key_exists($wf, $names)) {
		    $w = $e->wf ? \V::app()->om->findOne('Workflow', [ '_id' => $e->wf, 'aid' => $project->aid ]) : null;
		    $names[$wf] = $w && \V::app()->user->can('Workflow::read', [ 'object' => $w ]) ? (string)$w->name : null;
		}
		$label = $names[$wf] === null ? null : "{$names[$wf]} · " . \util\Format::datetime($e->start_at ?? null);
		if ($label !== null && $match($label))
		    $add('execution', $e->_id, $label, (string)$e->state);
	    }
	    $tools = new Tools([ '_id' => '', 'aid' => $project->aid, 'integrations' => [] ], $project, true);
	    foreach($tools->integrations as $i)
		if ($match($i['label']))
		    $add('integration', $i['key'], $i['label'], $i['kind'] === 'mcp_server' ? 'MCP server' : 'integration');
	}
	return $items;
    }

    //mentions $list ([ { kind, id, label } ]) as the text the model gets before the message ('' for none); $agent: the request (integrations put in use)
    public static function context(array $list, $project, $agent) {
	$lines = [];
	foreach(array_slice($list, 0, self::MAX_MENTIONS) as $c) {
	    $kind = (string)($c['kind'] ?? '');
	    $id = (string)($c['id'] ?? '');
	    try {
		$lines[] = match($kind) {
		    'table' => self::table($id, $project),
		    'workflow' => self::workflow($id, $project),
		    'kb' => self::kb($id, $project),
		    'file' => self::file($id, $project),
		    'execution' => self::execution($id, $project),
		    'integration' => self::integration($id, $agent, (string)($c['label'] ?? $id)),
		    default => null,
		};
	    } catch (\ErrorException $e) {
		$lines[] = '- ' . (self::KINDS[$kind] ?? $kind) . ' `' . ($c['label'] ?? $id) . '`: ' . $e->getMessage();
	    }
	}
	$lines = array_filter($lines);
	return $lines ? "The person points at these (they mentioned them with @):\n" . implode("\n", $lines) : '';
    }

    private static function table($id, $project) {
	foreach((array)(ServerTools::call('list_tables', [], $project, true)['tables'] ?? []) as $t)
	    if ($t['id'] === $id)
		return "- Data table `{$t['name']}` (id {$t['id']}), columns: " . implode(', ', array_map(fn($c) => "{$c['key']} ({$c['type']})", (array)$t['columns']));
	throw new \ErrorException('not available');
    }

    private static function workflow($id, $project) {
	$spec = ServerTools::call('get_workflow', [ 'workflow' => $id ], $project, true);
	$steps = array_map(fn($s) => "{$s['id']}: {$s['title']} ({$s['type']})", array_slice((array)$spec['steps'], 0, self::MAX_STEPS));
	return "- Workflow `{$spec['name']}` (id {$spec['id']}, {$spec['status']}), steps: " . implode('; ', $steps) . ' (get_workflow for the whole draft)';
    }

    private static function kb($id, $project) {
	foreach((array)(ServerTools::call('list_knowledge_bases', [], $project, true)['knowledge_bases'] ?? []) as $k)
	    if ($k['id'] === $id)
		return "- Knowledge base `{$k['name']}` (id {$k['id']}): " . ((string)$k['description'] !== '' ? $k['description'] : 'no description') . '; query_knowledge_base searches it';
	throw new \ErrorException('not available');
    }

    private static function file($id, $project) {
	$f = \util\Validator::rule('oid', $id) ? \V::app()->om->findOne('File', [ '_id' => $id, 'metadata.project' => $project->_id ]) : null;
	if (!$f || ($f->metadata['aid'] ?? $f->aid) != $project->aid || !\V::app()->user->can('File::read', [ 'object' => $f ]))
	    throw new \ErrorException('not available');
	return "- File `{$f->filename}` (id {$f->_id}, {$f->type}, " . (int)$f->length . ' bytes): read_file reads it';
    }

    private static function execution($id, $project) {
	$e = ServerTools::call('get_execution', [ 'id' => $id ], $project, true);
	return "- Execution {$e['execution']} of workflow `{$e['workflow']}`: {$e['state']}" . ($e['error'] ? ", error: {$e['error']}" : '') . ' (get_execution for its variables and log)';
    }

    private static function integration($key, $agent, $label) {
	$r = $agent->useIntegration($key);
	if (is_string($r))
	    throw new \ErrorException($r);
	return "- Integration `{$label}`: in use, its tools: " . implode(', ', (array)$r['tools']);
    }
}
