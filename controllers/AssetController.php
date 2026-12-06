<?php

/*
    the plugin's page script (js/projectchat.js, outside public_html): registered on every page by Plugin (its pages reached by pjax get no script files), so served without
    a session (the sign-in pages load it too); it holds no data. Cached by the browser (ETag; the URL carries the file's time)
*/

namespace plugins\ProjectChat\controllers;

class AssetController extends \sys\BaseController {
    public function script($req, $resp) {
	$file = dirname(__DIR__) . '/js/projectchat.js';
	$etag = '"' . md5_file($file) . '"';
	$resp->addHeader('Content-Type', 'application/javascript; charset=utf-8');
	$resp->addHeader('Cache-Control', 'public, max-age=86400');
	$resp->addHeader('ETag', $etag);
	if (trim((string)($req->headers['if-none-match'] ?? '')) === $etag)
	    $resp->status = 304;
	else
	    $resp->write(file_get_contents($file), true);
	\V::app()->end();
    }
}
