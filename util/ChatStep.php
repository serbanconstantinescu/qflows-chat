<?php

/*
    what util\agent\Tools takes for an AI step, for the project chat's integrations (util\Tools): the settings (cfg: <family>Credential, <family>Tools, <family>ApprovalMode: none,
    the chat asks itself), the execution the steps run in and its workflow (kept in memory, never saved), the step's id and title in their log lines
*/

namespace plugins\ProjectChat\util;

class ChatStep {
    public $wfid = 'project-chat';
    public $title = 'Project chat';

    public function __construct(public $exec, public $workflow, private array $config) {}

    public function cfg($key, $default = null) {
	return array_key_exists($key, $this->config) ? $this->config[$key] : $default;
    }
}
