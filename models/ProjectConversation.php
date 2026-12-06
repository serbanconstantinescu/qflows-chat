<?php

/*
    a conversation of the project chat (controllers\ChatController, util\Agent): one person's, in one project; only they see it (what the chat may read follows their permissions).
    One document per conversation, read as arrays and written through ObjectManager's inserts and updates (not save(): never in the audit log; its text is what the person and the
    model wrote).
    Fields: project, uid, title, state (idle | working: a job answers | waiting: a call waits for Run / Skip), job (the job answering), stop (the person asked it to stop),
	messages: [ { id, role: user | assistant, at, ... } ] (the newest MAX_MESSAGES)
	    user:      text, mode (ask | agent), context: [ { kind, id, label } ] (the @-mentions)
	    assistant: parts: [ { type: text, text, html } | { type: tool, id, tool, title, kind, writes, args, status (running | ok | error | asked | skipped), result, table, log }
	               | { type: chart, chart } | { type: diff, ... } ], usage, cost, credits, error
	pending (state waiting: the model's conversation of the turn as JSON, the round, the results so far, the calls asked, the decisions), allow_writes (the person's choice: writes
	run without asking, until something read from outside in the same request: util\Agent), integrations ({ key => credential id or '' }: the integrations and MCP servers in use),
	seen ({ workflow id => draft_rev }: the drafts the model read, util\Tools), checkpoints ([ { id, wf, name, nodes, at } ]: the drafts before the chat changed them, for Revert),
	created_at, updated_at
    Removed with its project or its person (Plugin: model:after-delete)
*/

namespace plugins\ProjectChat\models;

class ProjectConversation extends \sys\BaseModel {
    protected static $collection = 'project_conversations';
    public static $indexes = [
	[ [ 'aid' => 1, 'project' => 1, 'uid' => 1, 'updated_at' => -1 ], [] ],
	//removed with their project or person
	[ [ 'project' => 1 ], [] ],
	[ [ 'uid' => 1 ], [] ],
    ];

    //the messages kept; the conversations the page lists; the longest message of a person (characters); the checkpoints kept
    const MAX_MESSAGES = 200;
    const LIST_LIMIT = 50;
    const MAX_MESSAGE = 8000;
    const MAX_CHECKPOINTS = 30;

    const STATES = [ 'idle', 'working', 'waiting' ];

    public function getSchema() {
	return [
	    [ 'key' => 'project', 'type' => 'object', 'object' => 'Project', 'label' => 'Project', 'help' => false ],
	    [ 'key' => 'uid', 'type' => 'object', 'object' => 'User', 'label' => 'User', 'help' => false ],
	    [ 'key' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => false ],
	    [ 'key' => 'state', 'type' => 'text', 'label' => 'State', 'default' => 'idle', 'help' => false ],
	    [ 'key' => 'messages', 'type' => 'array', 'label' => 'Messages', 'help' => false ],
	];
    }

    //a new conversation of user $uid in project $project (of account $aid), titled after its first message => its id
    public static function start($aid, $project, $uid, $title) {
	$title = trim(preg_replace('/\s+/u', ' ', (string)$title));
	$now = new \MongoDB\BSON\UTCDateTime();
	return \V::app()->om->insertOne('ProjectConversation', \V::app()->om->create('ProjectConversation', [ 'aid' => $aid, 'project' => $project, 'uid' => $uid,
	    'title' => mb_strlen($title) > 80 ? mb_substr($title, 0, 79) . '…' : $title, 'state' => 'idle', 'messages' => [], 'integrations' => (object)[], 'seen' => (object)[], 'checkpoints' => [],
	    'allow_writes' => false, 'updated_at' => $now ]));
    }

    //conversation $id of user $uid in project $project, as an array; null when there is none
    public static function read($id, $aid, $project, $uid) {
	if (!\util\Validator::rule('oid', (string)$id))
	    return null;
	return \V::app()->om->findOne('ProjectConversation', [ '_id' => (string)$id, 'aid' => $aid, 'project' => $project, 'uid' => $uid ], [ 'arrays' => true ]);
    }

    //conversation $id as it is now (any person's: the job's)
    public static function byId($id, $aid) {
	return \V::app()->om->findOne('ProjectConversation', [ '_id' => (string)$id, 'aid' => $aid ], [ 'arrays' => true ]);
    }

    //user $uid's conversations in project $project, newest first: [ { _id, title, state, updated_at } ]
    public static function listFor($aid, $project, $uid) {
	return \V::app()->om->aggregate('ProjectConversation', [
	    [ '$match' => [ 'aid' => $aid, 'project' => $project, 'uid' => $uid ] ],
	    [ '$sort' => [ 'updated_at' => -1 ] ],
	    [ '$limit' => self::LIST_LIMIT ],
	    [ '$project' => [ 'title' => 1, 'state' => 1, 'updated_at' => 1 ] ],
	], [ 'typeMap' => \sys\Mongo::TYPEMAP ]);
    }

    //$fields set on conversation $conv (an array: _id, aid), with updated_at; $where: more conditions (e.g. the state it must be in) => whether it was changed
    public static function set(array $conv, array $fields, array $where = []) {
	return \V::app()->om->updateOne('ProjectConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ] + $where,
	    [ '$set' => $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ]) > 0;
    }

    //message $m added to conversation $conv (the oldest go past MAX_MESSAGES); $fields set with it
    public static function add(array $conv, array $m, array $fields = []) {
	\V::app()->om->updateOne('ProjectConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$push' => [ 'messages' => [ '$each' => [ $m ], '$slice' => -self::MAX_MESSAGES ] ], '$set' => $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ]);
    }

    //message $m (by its id) replaced in conversation $conv; $fields set with it
    public static function replace(array $conv, array $m, array $fields = []) {
	\V::app()->om->updateOne('ProjectConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$set' => [ 'messages.$[m]' => $m ] + $fields + [ 'updated_at' => new \MongoDB\BSON\UTCDateTime() ] ], [ 'arrayFilters' => [ [ 'm.id' => (string)$m['id'] ] ] ]);
    }

    //checkpoint $cp (a draft before the chat changed it) kept in conversation $conv
    public static function addCheckpoint(array $conv, array $cp) {
	\V::app()->om->updateOne('ProjectConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ],
	    [ '$push' => [ 'checkpoints' => [ '$each' => [ $cp ], '$slice' => -self::MAX_CHECKPOINTS ] ] ]);
    }

    public static function remove(array $conv) {
	\V::app()->om->deleteOne('ProjectConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ]);
    }

    //the conversations of a project or a person deleted ($o: the deleted model; hook model:after-delete)
    public static function afterModelDelete($o, $data = null) {
	$name = method_exists($o, 'getObjectName') ? $o->getObjectName() : '';
	if (!in_array($name, [ 'Project', 'User' ], true) || empty($o->_id))
	    return;
	\V::app()->om->acrossAccounts(fn() => \V::app()->om->deleteMany('ProjectConversation', [ $name === 'Project' ? 'project' : 'uid' => $o->_id ]));
    }
}
