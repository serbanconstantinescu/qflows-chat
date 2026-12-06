<?php
//the project chat (ChatController::index): the person's conversations on the left, the conversation (the plugin's js/projectchat.js); not set up: a note, with the
//Assistant settings link for who may change the account

$this->pageTitle = 'Chat';
$currentId = $current['id'] ?? null;
$rows = [];
foreach($conversations as $c)
    $rows[] = [
	'url' => \V::app()->createUrl('/ProjectChat/chat/index', [ 'conversation' => (string)$c['_id'] ]),
	'title' => (string)($c['title'] ?? '') !== '' ? (string)$c['title'] : 'A conversation',
	'at' => \util\Format::datetime($c['updated_at'] ?? null),
	'active' => (string)$c['_id'] === $currentId ? ' active' : '',
    ];
$newUrl = \V::app()->createUrl('/ProjectChat/chat/index');
$settingsUrl = \V::app()->createUrl('/assistant/settings');
$scriptUrl = \V::app()->createUrl('/ProjectChat/chat/script') . '?' . @filemtime(dirname(__DIR__, 2) . '/js/projectchat.js');
//the script loaded once (a page reached by pjax gets its inline scripts only), then started
if ($ready)
    \V::app()->cs->addPageScript(\util\VString::insert('(function(o) { const go = () => ProjectChat.start(o); if (window.ProjectChat) { go(); return; } '
	. 'const s = document.createElement("script"); s.src = {:src}; s.onload = go; document.head.appendChild(s); })({:options});', [
	'src' => \util\JSON::encode($scriptUrl),
	'options' => \util\JSON::encode([
	    'root' => 'project-chat',
	    'list' => 'project-chat-list',
	    'base' => \V::app()->createUrl('/ProjectChat/chat'),
	    'pageUrl' => $newUrl,
	    'conversation' => $current,
	    'readsData' => $readsData,
	    'project' => (string)$project->name,
	]),
    ]));
?>
<div class="p-3 d-flex flex-column" style="height: calc(100vh - 3.5rem)">
    <div class="d-flex align-items-center mb-2">
	<h4 class="mb-0 flex-fill"><i class="bi bi-chat-square-text me-2"></i>Chat <span class="text-muted fs-6">with <?= \V::app()->html->escape($project->name) ?></span></h4>
    </div>
    <?php if (!$ready): ?>
    <div class="alert alert-info">
	The chat uses the Assistant's model: connect to a server and choose a model in Assistant settings.
	<?php if ($canSettings): ?>
	<a href="<?= \V::app()->html->escape($settingsUrl) ?>" class="alert-link">Assistant settings</a>
	<?php endif; ?>
    </div>
    <?php else: ?>
    <div class="row g-3 flex-fill min-height-0">
	<div class="col-md-3 d-none d-md-flex flex-column h-100 min-height-0">
	    <a class="btn btn-sm btn-outline-primary mb-2" href="<?= \V::app()->html->escape($newUrl) ?>"><i class="bi bi-plus-lg me-1"></i>New conversation</a>
	    <div id="project-chat-list" class="list-group overflow-y-auto">
		<?php foreach($rows as $r): ?>
		<a class="list-group-item list-group-item-action small text-truncate<?= $r['active'] ?>" href="<?= \V::app()->html->escape($r['url']) ?>"><?= \V::app()->html->escape($r['title']) ?><div class="text-muted" style="font-size: .75rem"><?= \V::app()->html->escape($r['at']) ?></div></a>
		<?php endforeach; ?>
	    </div>
	</div>
	<div class="col-md-9 d-flex flex-column h-100 min-height-0">
	    <div id="project-chat" class="card shadow-sm flex-fill d-flex flex-column min-height-0"></div>
	</div>
    </div>
    <?php endif; ?>
</div>
