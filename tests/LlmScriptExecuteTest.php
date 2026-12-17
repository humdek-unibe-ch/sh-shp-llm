<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for LlmScriptService::execute_llm_script() return structure.
 *
 * Run: php tests/LlmScriptExecuteTest.php
 */

$failed = 0;
$total = 0;

function check($label, $condition)
{
    global $failed, $total;
    $total++;
    if ($condition) {
        echo "ok:   $label\n";
    } else {
        echo "FAIL: $label\n";
        $failed++;
    }
}

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/llm_script_execute_test_' . getmypid();
$service_dir = $root . '/server/service';
$real_service = str_replace('\\', '/', dirname(__DIR__)) . '/server/service';

function sandbox_write($path, $contents)
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

function sandbox_remove($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? sandbox_remove($path) : unlink($path);
    }
    rmdir($dir);
}

register_shutdown_function(function () use ($root) {
    sandbox_remove($root);
});

foreach (array('LlmScriptService.php', 'LlmScriptStructure.php', 'LlmTransaction.php', 'LlmErrorReporter.php') as $file) {
    sandbox_write($service_dir . '/' . $file, file_get_contents($real_service . '/' . $file));
}

sandbox_write($service_dir . '/base/BaseLlmService.php', <<<'PHP'
<?php
abstract class BaseLlmService
{
    protected $services;
    protected $db;

    public function __construct($services)
    {
        $this->services = $services;
        $this->db = $services->get_db();
    }

    protected function getLlmConfig()
    {
        return array(
            'llm_default_model' => 'test-model',
            'llm_temperature' => 1,
            'llm_max_tokens' => 64,
        );
    }
}
PHP
);

sandbox_write($service_dir . '/LlmService.php', "<?php\nclass LlmService { public function __construct(\$services) {} }\n");
sandbox_write($service_dir . '/LlmPromptRegistryService.php', "<?php\nclass LlmPromptRegistryService { public function __construct(\$services) {} }\n");
sandbox_write($service_dir . '/LlmScriptImageService.php', <<<'PHP'
<?php
class LlmScriptImageService
{
    public function __construct($max = 4) {}

    public function materializeVariables(array $variables, $userId, $scriptId = null)
    {
        return array('variables' => $variables, 'attachments' => array());
    }

    public function markersForPrompt(array $variables)
    {
        return $variables;
    }

    public function scrubBase64FromVariables(array $variables)
    {
        return $variables;
    }

    public function attachmentsForStorage(array $attachments)
    {
        return $attachments;
    }

    public function scrubBase64FromPrompt($prompt)
    {
        return $prompt;
    }

    public function appendImageGuideToPrompt($prompt, $combineResult, $sourceAttachments)
    {
        return $prompt;
    }

    public function buildApiMessages($prompt, array $attachments, $services, $model = null)
    {
        return array(array('role' => 'user', 'content' => $prompt));
    }
}
PHP
);

require_once $service_dir . '/LlmScriptService.php';

if (!defined('TRANSACTION_BY_LLM_SCRIPT')) {
    define('TRANSACTION_BY_LLM_SCRIPT', 'by_llm_script');
}
if (!defined('transactionTypes_insert')) {
    define('transactionTypes_insert', 'insert');
}
if (!defined('LLM_RESPONSE_MAX_ATTEMPTS')) {
    define('LLM_RESPONSE_MAX_ATTEMPTS', 3);
}

class ExecuteFakeDb
{
    public function query_db_first($sql, $params = array())
    {
        return null;
    }

    public function insert($table, $data)
    {
        return 42;
    }

    public function update_by_ids($table, $data, $ids)
    {
        return true;
    }

    public function mark_interpolation_values($values)
    {
        return $values;
    }

    public function replace_calced_values($content, $values, $escape_controls = true)
    {
        return $content;
    }

    public function unmark_interpolation_values($content, $chars = null)
    {
        return $content;
    }
}

class ExecuteFakeLlm
{
    public $replies = array();
    public $calls = array();
    public $updates = array();
    private $next_id = 10;

    public function addMessage()
    {
        return 1;
    }

    public function callLlmApi($messages, $model, $temperature, $max_tokens, $log_options)
    {
        $this->calls[] = array(
            'messages' => $messages,
            'is_validated' => array_key_exists('is_validated', $log_options) ? $log_options['is_validated'] : null,
        );
        $content = array_shift($this->replies);
        $id = $this->next_id++;
        return array(
            'content' => $content,
            'model' => $model,
            'usage' => array('total_tokens' => 3),
            'logged_message_id' => $id,
        );
    }

    public function updateMessage($message_id, $data)
    {
        $this->updates[] = array('id' => $message_id, 'data' => $data);
        return true;
    }
}

class ExecuteFakeUserInput
{
    public $saved = null;

    public function save_data($by, $table, $data)
    {
        $this->saved = array('table' => $table, 'data' => $data);
        return true;
    }
}

class ExecuteFakeTransaction
{
    const TABLE_SCHEDULED_JOBS = 'scheduledJobs';

    public function add_transaction()
    {
        return true;
    }
}

function make_execute_service($llm, $user_input)
{
    $service = (new ReflectionClass('LlmScriptService'))->newInstanceWithoutConstructor();
    $ref = new ReflectionClass('LlmScriptService');
    $db = $ref->getParentClass()->getProperty('db');
    $db->setValue($service, new ExecuteFakeDb());
    $llm_prop = $ref->getProperty('llmService');
    $llm_prop->setValue($service, $llm);
    $user_prop = $ref->getProperty('user_input');
    $user_prop->setValue($service, $user_input);
    $tx_prop = $ref->getProperty('transaction');
    $tx_prop->setValue($service, new ExecuteFakeTransaction());
    return $service;
}

$schema = json_encode(array(
    'type' => 'object',
    'required' => array('note'),
    'properties' => array(
        'note' => array('type' => 'string'),
        'criterion_1' => array(
            'type' => 'object',
            'properties' => array(
                'beurteilung' => array('type' => 'string'),
            ),
        ),
    ),
));

$llm = new ExecuteFakeLlm();
$llm->replies = array('plain reply');
$user_input = new ExecuteFakeUserInput();
$service = make_execute_service($llm, $user_input);
$off = $service->execute_llm_script('Say hello', array(), array(), 105, 'test-model', 1, 64, null, 'Off', false, false, null);
check('flag off returns the plain reply', !empty($off['result']) && $off['data']['content'] === 'plain reply');
check('flag off does not add flattened keys', !isset($off['data']['note']) && empty($off['return_structure_fields']));
check('flag off logs the reply as validated', count($llm->calls) === 1 && $llm->calls[0]['is_validated'] === true);
check('flag off prompt has no schema instruction', strpos($llm->calls[0]['messages'][0]['content'], 'JSON Schema') === false);

$llm = new ExecuteFakeLlm();
$llm->replies = array('{"note":"ok","criterion_1":{"beurteilung":"gut"}}');
$user_input = new ExecuteFakeUserInput();
$service = make_execute_service($llm, $user_input);
$on = $service->execute_llm_script('Return the note', array(), array(), 105, 'test-model', 1, 64, null, 'On', false, true, $schema);
check('flag on keeps the raw reply in content', !empty($on['result']) && $on['data']['content'] === '{"note":"ok","criterion_1":{"beurteilung":"gut"}}');
check('flag on puts flattened keys in result.data', ($on['data']['note'] ?? null) === 'ok' && ($on['data']['criterion_1_beurteilung'] ?? null) === 'gut');
check('flag on exposes the parsed fields', ($on['return_structure_fields']['note'] ?? null) === 'ok');
check('flag on logs the attempt as not yet validated', count($llm->calls) === 1 && $llm->calls[0]['is_validated'] === false);
check('flag on marks only the matching reply validated', $llm->updates === array(array('id' => 10, 'data' => array('is_validated' => 1))));
check('flag on appends the schema instruction', strpos($llm->calls[0]['messages'][0]['content'], 'JSON Schema') !== false);

$saved_ok = $service->save_llm_results($on, 105, 9, 'LLM_SCRIPT_test');
check('a successful structured run can be saved with the flattened keys', $saved_ok === true
    && ($user_input->saved['data']['note'] ?? null) === 'ok'
    && ($user_input->saved['data']['criterion_1_beurteilung'] ?? null) === 'gut'
    && ($user_input->saved['data']['content'] ?? null) === '{"note":"ok","criterion_1":{"beurteilung":"gut"}}');

$llm = new ExecuteFakeLlm();
$llm->replies = array('not json', '{"note":1}', '{"other":"x"}');
$user_input = new ExecuteFakeUserInput();
$service = make_execute_service($llm, $user_input);
$failed_run = $service->execute_llm_script('Return the note', array(), array(), 105, 'test-model', 1, 64, null, 'Fail', false, true, $schema);
check('invalid JSON is retried then failed', empty($failed_run['result']) && count($llm->calls) === 3);
check('failed schema attempts stay not validated', $llm->updates === array()
    && $llm->calls[0]['is_validated'] === false
    && $llm->calls[1]['is_validated'] === false
    && $llm->calls[2]['is_validated'] === false);
$save_failed = $service->save_llm_results($failed_run, 105, 9, 'LLM_SCRIPT_test');
check('a failed schema run saves no result row', $save_failed === false && $user_input->saved === null);

echo $failed === 0 ? "passed $total\n" : "failed $failed of $total\n";
exit($failed === 0 ? 0 : 1);
