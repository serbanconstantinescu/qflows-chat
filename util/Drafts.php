<?php

/*
    the workflows the project chat builds and changes (the project tools get_workflow, create_workflow, update_workflow: util\mcp\ServerTools, drafts only; people publish):
	seen        the draft each workflow had when the model read it (draft_rev): update_workflow is refused when the draft changed since (someone in the designer, another chat),
	            or when the model did not read it: it reads it again, nothing is lost
	checkpoint  the draft before each change, kept in the conversation (ProjectConversation::addCheckpoint): Revert puts it back (revert())
	diff        what a change did, for the conversation's card: the steps added, removed, changed, the connections
*/

namespace plugins\ProjectChat\util;

use plugins\ProjectChat\models\ProjectConversation;

class Drafts {
    //the largest draft kept as a checkpoint (bytes, as JSON): a larger one is changed without a way back
    const MAX_CHECKPOINT = 2097152;
    //the step titles a card lists of each kind
    const MAX_LISTED = 30;

    //before tool $name with $args in conversation $conv (project $project): update_workflow checked (read first, not changed since) => what after() needs (null: nothing);
    //\ErrorException: refused, as the tool's error
    public static function before($name, array $args, array $conv, $project) {
	if ($name !== 'update_workflow')
	    return null;
	$wf = self::find($args['workflow'] ?? '', $project);
	if (!$wf)
	    return null;
	$seen = (array)($conv['seen'] ?? []);
	$id = (string)$wf->_id;
	if (!array_key_exists($id, $seen))
	    throw new \ErrorException("read the workflow `{$wf->name}` with get_workflow first, then send its whole new draft");
	if ((int)$seen[$id] !== (int)$wf->draft_rev)
	    throw new \ErrorException("the draft of `{$wf->name}` changed since you read it (someone may be editing it in the designer): read it again with get_workflow, then send your change on top of it");
	return [ 'wf' => $id, 'name' => (string)$wf->name, 'nodes' => array_values(is_array($wf->nodes) ? $wf->nodes : []) ];
    }

    //after tool $name succeeded with $result (its answer, an array), $before (before()): the draft's revision remembered, a checkpoint kept => the card's part (null: none) and the
    //fields to set on the conversation
    public static function after($name, array $result, $before, array $conv, $project) {
	if (!in_array($name, [ 'get_workflow', 'create_workflow', 'update_workflow' ], true))
	    return [ null, [] ];
	$wf = self::find($result['id'] ?? '', $project);
	if (!$wf)
	    return [ null, [] ];
	$id = (string)$wf->_id;
	$fields = [ "seen.{$id}" => (int)$wf->draft_rev ];
	if ($name === 'get_workflow')
	    return [ null, $fields ];
	$nodes = array_values(is_array($wf->nodes) ? $wf->nodes : []);
	$part = [ 'type' => 'diff', 'wf' => $id, 'name' => (string)$wf->name, 'url' => \V::app()->createUrl('/workflow/index', [ 'id' => $wf->_id ]), 'created' => $name === 'create_workflow',
	    'problems' => count(array_filter((array)($result['problems'] ?? []), fn($p) => ($p['level'] ?? '') === 'error')) ];
	if ($name === 'create_workflow') {
	    $part += self::diff([], $nodes);
	    return [ $part, $fields ];
	}
	$part += self::diff((array)$before['nodes'], $nodes);
	$json = \util\JSON::encode($before['nodes'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	if (strlen($json) <= self::MAX_CHECKPOINT) {
	    $cp = [ 'id' => bin2hex(random_bytes(6)), 'wf' => $id, 'name' => $before['name'], 'nodes' => $json, 'at' => new \MongoDB\BSON\UTCDateTime() ];
	    ProjectConversation::addCheckpoint($conv, $cp);
	    $part['checkpoint'] = $cp['id'];
	}
	return [ $part, $fields ];
    }

    //what changed from steps $old to $new (the drafts' elements): { added, removed, changed: [ step titles ], connections: the connections added or removed }
    public static function diff(array $old, array $new) {
	[ $oldSteps, $oldEdges ] = self::split($old);
	[ $newSteps, $newEdges ] = self::split($new);
	$title = fn($n) => trim((string)($n['title'] ?? '')) !== '' ? (string)$n['title'] : (string)($n['fqname'] ?? $n['wfid']);
	$added = $removed = $changed = [];
	foreach($newSteps as $id => $n) {
	    if (!isset($oldSteps[$id]))
		$added[] = $title($n);
	    elseif (self::signature($oldSteps[$id]) !== self::signature($n))
		$changed[] = $title($n);
	}
	foreach($oldSteps as $id => $n)
	    if (!isset($newSteps[$id]))
		$removed[] = $title($n);
	$connections = count(array_diff_key($newEdges, $oldEdges)) + count(array_diff_key($oldEdges, $newEdges));
	return [ 'added' => array_slice($added, 0, self::MAX_LISTED), 'removed' => array_slice($removed, 0, self::MAX_LISTED), 'changed' => array_slice($changed, 0, self::MAX_LISTED),
	    'connections' => $connections ];
    }

    //the steps of checkpoint $cpId of conversation $conv put back as the draft of its workflow, by the signed-in user (Workflow::update) => [ the workflow, its new revision ];
    //\ErrorException when it cannot be
    public static function revert(array $conv, $cpId, $project) {
	$cp = null;
	foreach((array)($conv['checkpoints'] ?? []) as $c)
	    if ((string)($c['id'] ?? '') === (string)$cpId)
		$cp = $c;
	if (!$cp)
	    throw new \ErrorException('This change can no longer be reverted');
	$wf = self::find($cp['wf'], $project);
	if (!$wf)
	    throw new \ErrorException('The workflow is no longer in the project');
	if (!\V::app()->user->can('Workflow::update', [ 'object' => $wf ]))
	    throw new \ErrorException('You may not change this workflow');
	$nodes = json_decode((string)$cp['nodes'], true);
	if (!is_array($nodes))
	    throw new \ErrorException('This change can no longer be reverted');
	$wf->nodes = $nodes;
	if (!$wf->validatesDraft() || !$wf->save())
	    throw new \ErrorException('The draft could not be saved: ' . implode('; ', array_map(fn($l) => implode(', ', (array)$l), (array)$wf->errors())));
	return [ $wf, (int)$wf->draft_rev ];
    }

    //the workflow of the project with id or name $ref
    private static function find($ref, $project) {
	$ref = trim((string)$ref);
	if ($ref === '')
	    return null;
	return \V::app()->om->findOne('Workflow', [ 'aid' => $project->aid, 'project' => $project->_id ] + (\util\Validator::rule('oid', $ref) ? [ '_id' => $ref ] : [ 'name' => $ref ]));
    }

    //[ steps by wfid, connections by from:port>to:port ]
    private static function split(array $nodes) {
	$steps = $edges = [];
	foreach($nodes as $n) {
	    if (!is_array($n))
		continue;
	    if (!empty($n['isNode']) && isset($n['wfid']))
		$steps[(string)$n['wfid']] = $n;
	    elseif (!empty($n['isEdge']))
		$edges[($n['fromNode'] ?? '') . ':' . ($n['fromPort'] ?? 0) . '>' . ($n['toNode'] ?? '') . ':' . ($n['toPort'] ?? 0)] = true;
	}
	return [ $steps, $edges ];
    }

    //what a step is, its place on the canvas left out
    private static function signature(array $n) {
	return \util\JSON::encode([ $n['fqname'] ?? '', $n['title'] ?? '', $n['parentId'] ?? '', $n['config'] ?? [] ]);
    }
}
