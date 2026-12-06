<?php

/*
    ProjectChat: a chat with the current project (sidebar: Chat). The person asks about the project's data and has workflows built or changed, in their own words; the model works with
    the project's tools as that person (their permissions): data tables, workflows (drafts), files, knowledge bases, variables, executions, the integrations and MCP servers the project
    can use, charts. Ask mode reads only; Agent mode also changes things, each change run or skipped by the person (or allowed for the conversation). Workflow changes are shown as
    what was added, removed and changed, and can be reverted.
    On the account's Assistant (its provider, model and monthly budget or System credits: Assistant settings), with its data access (Structure only: no rows, files, integrations).
    Kept in its own repository, cloned into app/plugins/, off unless plugins.json names it (plugins.json.example: this plugin's entry).
      controllers/ChatController   the page and its requests (/ProjectChat/chat/...)
      models/ProjectConversation   the conversations (one person's each)
      util/Agent                   the answer: a daemon job per message, the model's turns (util\ai\ChatLoop) and the tool calls
      util/Tools                   the tools of a request; util/ChatStep: what util\agent\Tools takes for an AI step
      util/Drafts                  the workflow changes: read first, checkpoints, diff, revert
      util/Mentions                the @-mentions; util/Tables: a result saved as a data table
      js/projectchat.js            the page's script: registered on every page here (pages reached by pjax get no script files), served by controllers/AssetController
    this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: projectchat; checks.php)
*/

namespace plugins\ProjectChat;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'ProjectConversation' => [
		'class' => __NAMESPACE__ . '\\models\\ProjectConversation',
	    ],
	]);

	//the page's script on every page, as the core's (layouts/_scripts.php): the chat page reached by pjax only starts it
	if (\V::app()->config('app.mode') == 'web')
	    \V::app()->cs->addPageScriptFile(\V::app()->createUrl('/ProjectChat/asset/script') . '?' . @filemtime(__DIR__ . '/js/projectchat.js'));

	//the conversations go with their project or their person
	\V::app()->hooks->addHook('model:after-delete', [ models\ProjectConversation::class, 'afterModelDelete' ]);

	//the sidebar's project menu
	\V::app()->hooks->addHook('layout:aside-project-menu', function($project) {
	    echo \V::app()->html->link('<i class="bi bi-chat-square-text"></i> Chat', '/ProjectChat/chat/index', [ 'class' => 'nav-link', 'escape' => false ]);
	});

	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
