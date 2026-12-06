<?php

/*
    the ProjectChat plugin's checks, run by the core's check suite (commands\CheckCommand, hook check:suites: Plugin): each a closure run as a method of the check command (->check()).
      projectchat   without the database or a model: a workflow change as the card shows it (util\Drafts::diff: steps added, removed, changed - not moved -, connections), a result's
                    table (util\Agent::tableOf: the first list of objects, its columns, values as text, nested values as JSON, none for plain values)
    The conversation itself (the job, the tools as the person, Run / Skip, Revert) is not checked here: it needs a model and a signed-in person
*/

return [
    'projectchat' => function() {
	$D = \plugins\ProjectChat\util\Drafts::class;
	$A = \plugins\ProjectChat\util\Agent::class;
	$n = fn($id, $fq, $config = [], $title = null, $x = 0) => [ 'wfid' => $id, 'isNode' => true, 'parentId' => null, 'fqname' => $fq, 'title' => $title ?? $id,
	    'geometry' => [ 'x' => $x, 'y' => 0, 'w' => 120, 'h' => 120 ], 'config' => $config ];
	$e = fn($from, $to, $port = 0) => [ 'wfid' => "e-{$from}-{$to}", 'isEdge' => true, 'fromNode' => $from, 'fromPort' => $port, 'toNode' => $to, 'toPort' => 0 ];

	$old = [ $n('start', 'trigger::manual', [], 'Start'), $n('a', 'app::set', [ 'variable' => 'x', 'value' => '1' ], 'Set x'), $n('b', 'app::set', [], 'Gone'), $e('start', 'a'), $e('a', 'b') ];
	$new = [ $n('start', 'trigger::manual', [], 'Start', 300), $n('a', 'app::set', [ 'variable' => 'x', 'value' => '2' ], 'Set x'), $n('c', 'core::if', [], 'Check'), $e('start', 'a'), $e('a', 'c') ];
	$this->check('projectchat: a change: added, removed, changed (a moved step is not), connections added and removed',
	    [ 'added' => [ 'Check' ], 'removed' => [ 'Gone' ], 'changed' => [ 'Set x' ], 'connections' => 2 ], $D::diff($old, $new));
	$this->check('projectchat: a new workflow: every step added', [ [ 'Start', 'Set x', 'Gone' ], [], 2 ], array_values(array_intersect_key($D::diff([], $old), [ 'added' => 1, 'removed' => 1, 'connections' => 1 ])));

	$this->check('projectchat: a result\'s table: the rows of { rows, count }, columns of all rows, values as text, nested as JSON, total', [
	    'columns' => [ 'id', 'name', 'paid', 'tags' ], 'rows' => [ [ '1', 'Ana', 'true', '' ], [ '2', 'Bob', 'false', '["a","b"]' ] ], 'total' => 2 ],
	    $A::tableOf([ 'rows' => [ [ 'id' => 1, 'name' => 'Ana', 'paid' => true ], [ 'id' => 2, 'name' => 'Bob', 'paid' => false, 'tags' => [ 'a', 'b' ] ] ], 'count' => 2 ]));
	$this->check('projectchat: a table of a list itself; none for plain values, a list of texts, an empty list', [ [ 'k' ], null, null, null ], [
	    $A::tableOf([ [ 'k' => 'v' ] ])['columns'] ?? null, $A::tableOf([ 'count' => 3 ]), $A::tableOf([ 'names' => [ 'a', 'b' ] ]), $A::tableOf([ 'rows' => [] ]) ]);
	$long = str_repeat('x', $A::TABLE_CELL + 10);
	$this->check('projectchat: a long value cut on the card', mb_substr($long, 0, $A::TABLE_CELL) . '…', $A::tableOf([ [ 'v' => $long ] ])['rows'][0][0] ?? null);
    },
];
