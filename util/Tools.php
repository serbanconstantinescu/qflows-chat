<?php

/*
    the tools of one request of the project chat (util\Agent), as the person who wrote it (\V::app()->user: their permissions apply, as on the pages):
	project       the project's own tools (util\mcp\ServerTools::forModels: data tables, workflows - drafts -, files, knowledge bases, variables, executions); with the Assistant's
	              data access Structure only (AssistantSettings::readsData) only the structure tools, their results without the data (ServerTools::structureOnly)
	integration   the operations of the integrations in use (util\agent\Tools: each step's operations, the steps run in an execution kept in memory, never saved: their log lines go
	              to the call's card); one credential per integration, among those the person may read
	mcp           the tools of the MCP servers in use: the installation's enabled for the account (NodeAppAi::localServers) and the project's MCP server credentials
	chat          show_chart (a chart in the answer); list_integrations, use_integration (what the conversation uses: the integrations and MCP servers are offered on demand,
	              there may be hundreds of tools)
    Without the data access (Structure only) the integrations and MCP servers are not offered: they read data.
    Each tool: [ name, kind, title, description, schema, writes (it changes something: not marked read-only), taints (its result comes from outside or is the project's data:
    util\Agent wraps it and asks before writes), run: fn(array $args) => [ value (an array, or text), isError, images ] ]
    The account's AI policy (models\agent\AgentPolicy: Account settings > AI) applies as for the AI steps: the integrations it denies, the writes it does not allow are left out.
*/

namespace plugins\ProjectChat\util;

use util\mcp\ServerTools;

class Tools {
    //an MCP server's or an integration's call (s)
    const TIMEOUT = 60;
    //chart types and their most datasets / points
    const CHART_TYPES = [ 'bar', 'line', 'pie', 'doughnut' ];
    const MAX_DATASETS = 10;
    const MAX_POINTS = 500;
    //the key of an MCP server among the integrations: server:<id>; of the project's MCP server credentials: the family `mcp`
    const SERVER = 'server:';
    const MCP = 'mcp';

    public $tools = [];
    //the integrations offered: key => [ key, label, kind (integration | mcp_server), credentials: [ id => name ] (none: a public service, or a server), in_use ]
    public $integrations = [];
    //why an integration in use is not offered now (key => message)
    public $unavailable = [];

    private $conv;
    private $project;
    private $readsData;
    private $policy;
    private $clients = [];
    //the execution the integrations' steps run in (never saved), its workflow
    private $exec;
    private $workflow;
    //what show_chart drew in this request (util\Agent puts them in the answer)
    public $charts = [];

    public function __construct(array $conv, $project, $readsData) {
	$this->conv = $conv;
	$this->project = $project;
	$this->readsData = (bool)$readsData;
	$this->policy = \models\agent\AgentPolicy::ofAccount($project->aid);
	$this->exec = \V::app()->om->create('WfExecution', [ 'aid' => $project->aid, 'project' => $project->_id, 'wf' => null, 'nodes' => [], 'trigger' => 'chat',
	    'input' => [ 'project_chat' => (string)$conv['_id'] ] ]);
	$this->workflow = \V::app()->om->create('Workflow', [ 'aid' => $project->aid, 'project' => $project->_id, 'name' => 'Project chat' ]);
	$this->build();
    }

    //the tools as the API takes them ([ { name, description, input_schema } ]): $mode ask: only those that do not change anything
    public function forModel($mode) {
	$list = [];
	foreach($this->tools as $t) {
	    if ($mode === 'ask' && $t['writes'])
		continue;
	    $schema = json_decode(\util\JSON::encode($t['schema'] ?: [ 'type' => 'object', 'properties' => (object)[] ]));
	    if (is_object($schema) && !isset($schema->properties))
		$schema->properties = (object)[];
	    $list[] = [ 'name' => $t['name'], 'description' => mb_substr((string)$t['description'], 0, 1000), 'input_schema' => $schema ];
	}
	return $list;
    }

    //tool $name run with $args => [ value, isError, images, log: the integration step's log lines ]
    public function call($name, array $args) {
	$t = $this->tools[$name] ?? null;
	if (!$t)
	    return [ "unknown tool `{$name}`", true, [], [] ];
	$before = count((array)$this->exec->log);
	try {
	    [ $value, $isError, $images ] = ($t['run'])($args);
	} catch (\ErrorException $e) {
	    [ $value, $isError, $images ] = [ $e->getMessage(), true, [] ];
	} catch (\Throwable $e) {
	    \V::app()->log->error("ProjectChat: tool {$name} failed: " . $e->getMessage());
	    [ $value, $isError, $images ] = [ 'the tool failed: ' . $e->getMessage(), true, [] ];
	}
	$log = array_map(fn($l) => (string)($l['message'] ?? ''), array_slice((array)$this->exec->log, $before));
	return [ $value, (bool)$isError, (array)$images, $log ];
    }

    //the MCP sessions closed
    public function close() {
	foreach($this->clients as $c) {
	    try {
		$c->close();
	    } catch (\Throwable $e) {}
	}
	$this->clients = [];
    }

    // ------------------------------------------------------------------------------------

    private function build() {
	$project = $this->project;
	$readsData = $this->readsData;
	foreach(ServerTools::forModels() as $t) {
	    if (!$readsData && !in_array($t['name'], ServerTools::STRUCTURE_TOOLS, true))
		continue;
	    $name = $t['name'];
	    $this->add([ 'name' => $name, 'kind' => 'project', 'title' => $t['title'] ?? $name, 'description' => $t['description'], 'schema' => $t['inputSchema'],
		'writes' => ($t['annotations']['readOnlyHint'] ?? false) !== true, 'taints' => !in_array($name, ServerTools::STRUCTURE_TOOLS, true),
		'run' => function(array $args) use ($t, $project, $readsData, $name) {
		    [ $result, $images ] = ($t['run'])($args, $project, true);
		    return [ $readsData ? $result : ServerTools::structureOnly($name, $result), false, $images ];
		} ]);
	}
	$this->add([ 'name' => 'show_chart', 'kind' => 'chat', 'title' => 'Show a chart', 'writes' => false, 'taints' => false,
	    'description' => 'Shows the person a chart in your answer (bar, line, pie, doughnut), drawn from numbers you have (e.g. a table\'s rows you added up). Use it when a chart says more than a table: '
		. 'trends over time, comparisons. The labels are the x axis (bar, line) or the slices (pie, doughnut); each dataset one series of numbers, one per label.',
	    'schema' => [ 'type' => 'object', 'properties' => [
		'type' => [ 'type' => 'string', 'enum' => self::CHART_TYPES ],
		'title' => [ 'type' => 'string' ],
		'labels' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
		'datasets' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'label' => [ 'type' => 'string' ], 'data' => [ 'type' => 'array', 'items' => [ 'type' => 'number' ] ] ],
		    'required' => [ 'data' ] ] ],
		'x_label' => [ 'type' => 'string' ],
		'y_label' => [ 'type' => 'string' ],
	    ], 'required' => [ 'type', 'labels', 'datasets' ] ],
	    'run' => fn(array $args) => $this->chart($args) ]);
	if (!$readsData)
	    return;

	$this->listIntegrations();
	$this->add([ 'name' => 'list_integrations', 'kind' => 'chat', 'title' => 'List integrations', 'writes' => false, 'taints' => false,
	    'description' => 'The integrations (services with their own operations: CRM, ticketing, mail, cloud, IT systems, ...) and MCP servers this project can use, with the credentials to choose from '
		. 'and those in use in this conversation. Use one with use_integration: its tools are offered to you from then on.',
	    'schema' => [ 'type' => 'object', 'properties' => (object)[] ],
	    'run' => fn(array $args) => [ [ 'integrations' => array_values(array_map(fn($i) => [ 'integration' => $i['key'], 'label' => $i['label'], 'kind' => $i['kind'],
		'credentials' => array_map(fn($id, $n) => [ 'id' => $id, 'name' => $n ], array_keys($i['credentials']), $i['credentials']), 'in_use' => $i['in_use'] ]
		+ (isset($this->unavailable[$i['key']]) ? [ 'error' => $this->unavailable[$i['key']] ] : []), $this->integrations)) ], false, [] ] ]);
	$this->add([ 'name' => 'use_integration', 'kind' => 'chat', 'title' => 'Use an integration', 'writes' => false, 'taints' => false,
	    'description' => 'Starts using an integration or MCP server of list_integrations in this conversation (with one of its credentials, when it has several: another one replaces it): '
		. 'its tools are offered to you from your next step on. Returns their names.',
	    'schema' => [ 'type' => 'object', 'properties' => [
		'integration' => [ 'type' => 'string', 'description' => 'Its `integration` key (list_integrations)' ],
		'credential' => [ 'type' => 'string', 'description' => 'The credential\'s id, when it has several' ],
	    ], 'required' => [ 'integration' ] ],
	    'run' => fn(array $args) => $this->useIntegration($args) ]);

	foreach((array)($this->conv['integrations'] ?? []) as $key => $cred) {
	    try {
		$this->integrationTools((string)$key, (string)$cred);
	    } catch (\ErrorException $e) {
		$this->unavailable[(string)$key] = $e->getMessage();
	    }
	}
    }

    //tool $t added, unless the account's policy does not allow it
    private function add(array $t) {
	if (!$this->policy->allowsTool($t))
	    return;
	$this->tools[$t['name']] = $t;
    }

    //the integrations the project can use (integrations), those in use marked
    private function listIntegrations() {
	$aid = $this->project->aid;
	$inUse = (array)($this->conv['integrations'] ?? []);
	$can = fn($c) => \V::app()->user->can('Credential::read', [ 'object' => $c ]);
	foreach(\util\agent\Tools::families() as $key => $fam) {
	    if (!$this->policy->familyAllowed($key) || !\util\agent\Tools::operations($key))
		continue;
	    $creds = [];
	    if (($fam['credential'] ?? true) !== false) {
		foreach(\util\agent\Tools::credentialChoices($key, $aid, $this->project->_id) as $id => $label) {
		    $c = \V::app()->om->findById('Credential', $id);
		    if ($c && $can($c))
			$creds[(string)$id] = (string)$label;
		}
		if (!$creds)
		    continue;
	    }
	    $this->integrations[$key] = [ 'key' => $key, 'label' => (string)$fam['label'], 'kind' => 'integration', 'credentials' => $creds, 'in_use' => array_key_exists($key, $inUse) ];
	}
	$mcp = [];
	foreach(\models\Credential::choicesFor(self::MCP, $aid, $this->project->_id) as $c) {
	    $o = \V::app()->om->findById('Credential', $c['value']);
	    if ($o && $can($o))
		$mcp[(string)$c['value']] = (string)$c['label'];
	}
	if ($mcp)
	    $this->integrations[self::MCP] = [ 'key' => self::MCP, 'label' => 'MCP servers of the project', 'kind' => 'mcp_server', 'credentials' => $mcp, 'in_use' => array_key_exists(self::MCP, $inUse) ];
	foreach(\models\node\NodeAppAi::localServers($aid) as $id => $s)
	    $this->integrations[self::SERVER . $id] = [ 'key' => self::SERVER . $id, 'label' => (string)$s['label'] . ((string)$s['description'] !== '' ? ': ' . $s['description'] : ''),
		'kind' => 'mcp_server', 'credentials' => [], 'in_use' => array_key_exists(self::SERVER . $id, $inUse) ];
    }

    //use_integration: integration `integration` with credential `credential` in use from now on (util\Agent saves it in the conversation) => its tools' names
    private function useIntegration(array $args) {
	$key = trim((string)($args['integration'] ?? ''));
	$i = $this->integrations[$key] ?? null;
	if (!$i)
	    return [ "no integration `{$key}`: one of list_integrations", true, [] ];
	$cred = trim((string)($args['credential'] ?? ''));
	if ($i['credentials']) {
	    if ($cred === '' && count($i['credentials']) === 1)
		$cred = (string)array_key_first($i['credentials']);
	    if (!isset($i['credentials'][$cred]))
		return [ 'credential: one of ' . implode(', ', array_map(fn($id, $n) => "{$id} ({$n})", array_keys($i['credentials']), $i['credentials'])), true, [] ];
	}
	//the tools of the integration it replaces go
	$this->tools = array_filter($this->tools, fn($t) => ($t['integration'] ?? null) !== $key);
	$names = $this->integrationTools($key, $cred);
	$this->conv['integrations'][$key] = $cred;
	$this->integrations[$key]['in_use'] = true;
	unset($this->unavailable[$key]);
	return [ [ 'integration' => $key, 'tools' => $names, 'note' => 'These tools are yours from your next step on' ], false, [] ];
    }

    //what the conversation uses now: { key => credential } (util\Agent saves it)
    public function inUse() {
	return (array)($this->conv['integrations'] ?? []);
    }

    //the tools of integration $key with credential $cred added => their names; \ErrorException when it is not available
    private function integrationTools($key, $cred) {
	$i = $this->integrations[$key] ?? null;
	if (!$i)
	    throw new \ErrorException('no longer available in this project');
	if ($i['credentials'] && !isset($i['credentials'][$cred]))
	    throw new \ErrorException('its credential is no longer available');
	$before = array_keys($this->tools);
	if ($i['kind'] === 'mcp_server') {
	    if ($key === self::MCP) {
		$c = \models\Credential::findFor($this->exec, $cred, self::MCP);
		if (!$c)
		    throw new \ErrorException('its credential is no longer available');
		$client = $c->client(self::TIMEOUT);
		$this->clients[] = $client;
		$tools = \models\node\NodeAppAi::mcpTools($client, self::MCP, "MCP server `{$c->name}`", (string)$c->name, null);
	    } else {
		$s = \models\node\NodeAppAi::localServers($this->project->aid)[substr($key, strlen(self::SERVER))] ?? null;
		if (!$s)
		    throw new \ErrorException('no longer enabled for this account');
		$client = ($s['open'])(self::TIMEOUT);
		$this->clients[] = $client;
		$tools = \models\node\NodeAppAi::mcpTools($client, substr($key, strlen(self::SERVER)), (string)$s['label'], (string)$s['label'], $s['tools'] ?? null);
	    }
	    foreach($tools as $t)
		$this->add([ 'name' => $t['name'], 'kind' => 'mcp', 'integration' => $key, 'title' => $t['title'], 'description' => $t['description'], 'schema' => $t['schema'],
		    'writes' => $t['writes'], 'taints' => true, 'run' => $t['run'] ]);
	} else {
	    $step = new ChatStep($this->exec, $this->workflow, [ "{$key}Credential" => $i['credentials'] ? $cred : \util\agent\Tools::NO_CREDENTIAL,
		"{$key}Tools" => array_keys(\util\agent\Tools::operations($key)), "{$key}ApprovalMode" => 'none' ]);
	    foreach(\util\agent\Tools::tools($step) as $t)
		$this->add([ 'name' => $t['name'], 'kind' => 'integration', 'family' => $t['family'], 'integration' => $key, 'title' => $t['askMeta']['label'] ?? $t['name'],
		    'description' => $t['description'], 'schema' => $t['schema'], 'writes' => $t['writes'], 'taints' => true, 'run' => $t['run'] ]);
	}
	return array_values(array_diff(array_keys($this->tools), $before));
    }

    //show_chart: the chart checked and kept for the answer
    private function chart(array $args) {
	$type = (string)($args['type'] ?? '');
	if (!in_array($type, self::CHART_TYPES, true))
	    return [ 'type: one of ' . implode(', ', self::CHART_TYPES), true, [] ];
	$labels = array_map(fn($l) => mb_substr(is_scalar($l) ? (string)$l : \util\JSON::encode($l), 0, 100), array_slice(array_values((array)($args['labels'] ?? [])), 0, self::MAX_POINTS));
	$sets = [];
	foreach(array_slice(array_values((array)($args['datasets'] ?? [])), 0, self::MAX_DATASETS) as $d) {
	    if (!is_array($d) || !is_array($d['data'] ?? null))
		return [ 'datasets: each { label, data: [ numbers ] }', true, [] ];
	    $sets[] = [ 'label' => mb_substr((string)($d['label'] ?? ''), 0, 100), 'data' => array_map(fn($v) => is_numeric($v) ? $v + 0 : null, array_slice(array_values($d['data']), 0, self::MAX_POINTS)) ];
	}
	if (!$labels || !$sets)
	    return [ 'give labels and at least one dataset', true, [] ];
	$this->charts[] = [ 'type' => $type, 'title' => mb_substr((string)($args['title'] ?? ''), 0, 200), 'labels' => $labels, 'datasets' => $sets,
	    'x_label' => mb_substr((string)($args['x_label'] ?? ''), 0, 100), 'y_label' => mb_substr((string)($args['y_label'] ?? ''), 0, 100) ];
	return [ [ 'shown' => true ], false, [] ];
    }
}
