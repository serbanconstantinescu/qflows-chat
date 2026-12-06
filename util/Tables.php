<?php

/*
    a result's table (util\Agent::tableOf: the rows a card shows) saved as a new data table of the project, by the signed-in person (util\mcp\ServerTools create_table, insert_rows:
    their permissions, the column rules): the columns' keys made from their names, number when every value is a number, else text
*/

namespace plugins\ProjectChat\util;

use util\mcp\ServerTools;

class Tables {
    //table $table ({ columns, rows }) as data table $name of project $project => { name, rows, url }; \ErrorException when it cannot be
    public static function save($name, array $table, $project) {
	$name = trim((string)$name);
	if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name))
	    throw new \ErrorException('Name: letters, digits or underscore, not starting with a digit');
	$keys = [];
	$columns = [];
	foreach(array_values((array)$table['columns']) as $i => $label) {
	    $key = strtolower(trim(preg_replace('/[^A-Za-z0-9_]+/', '_', (string)$label), '_'));
	    if ($key === '' || preg_match('/^\d/', $key) || in_array($key, array_merge(ServerTools::KEYS_TAKEN, [ 'aid', 'created_at', 'updated_at' ]), true))
		$key = 'c_' . ($key !== '' ? $key : $i + 1);
	    while(in_array($key, $keys, true))
		$key .= '_' . ($i + 1);
	    $keys[] = $key;
	    $values = array_filter(array_map(fn($r) => $r[$i] ?? '', (array)$table['rows']), fn($v) => $v !== '');
	    $numeric = $values && count(array_filter($values, 'is_numeric')) === count($values);
	    $columns[] = [ 'key' => $key, 'label' => mb_substr((string)$label, 0, 100), 'type' => $numeric ? 'number' : 'text' ];
	}
	$made = ServerTools::call('create_table', [ 'name' => $name, 'columns' => $columns ], $project, true);
	$rows = [];
	foreach((array)$table['rows'] as $r) {
	    $row = [];
	    foreach($keys as $i => $key)
		if (($r[$i] ?? '') !== '')
		    $row[$key] = $columns[$i]['type'] === 'number' ? $r[$i] + 0 : (string)$r[$i];
	    $rows[] = $row;
	}
	$id = (string)($made['table']['id'] ?? '');
	foreach(array_chunk(array_values(array_filter($rows)), ServerTools::MAX_INSERT) as $chunk)
	    ServerTools::call('insert_rows', [ 'table' => $id, 'rows' => $chunk ], $project, true);
	return [ 'name' => $name, 'rows' => count(array_filter($rows)), 'url' => '/datatable/manage/' . $id ];
    }
}
