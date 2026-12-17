<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for script return structure (plugin v1.13.0).
 *
 * Run: php tests/LlmScriptStructureTest.php
 */

require_once __DIR__ . '/../server/service/LlmScriptStructure.php';
require_once __DIR__ . '/../server/service/LlmScriptService.php';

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

$valid_schema = json_encode(array(
    'type' => 'object',
    'required' => array('feedback', 'bestanden'),
    'properties' => array(
        'feedback' => array('type' => 'string'),
        'bestanden' => array('type' => 'string', 'enum' => array('pass', 'fail')),
        'criterion_1' => array(
            'type' => 'object',
            'properties' => array(
                'beurteilung' => array('type' => 'string'),
            ),
        ),
    ),
    'additionalProperties' => false,
));

$off = LlmScriptStructure::validateAuthorSchema(false, '');
check('checkbox off does not require a schema', $off['ok'] === true);

$missing = LlmScriptStructure::validateAuthorSchema(true, '');
check('schema reject on save when the checkbox is on and the schema is missing', $missing['ok'] === false);

$not_json = LlmScriptStructure::validateAuthorSchema(true, '{');
check('schema reject on save when the schema is not JSON', $not_json['ok'] === false);

$not_object = LlmScriptStructure::validateAuthorSchema(true, '[]');
check('schema reject on save when the schema is not an object schema', $not_object['ok'] === false);

$reserved = LlmScriptStructure::validateAuthorSchema(true, json_encode(array(
    'type' => 'object',
    'properties' => array('content' => array('type' => 'string')),
)));
check('schema reject on save when a property uses a reserved result column', $reserved['ok'] === false);

$unsafe = LlmScriptStructure::validateAuthorSchema(true, json_encode(array(
    'type' => 'object',
    'properties' => array('bad-name' => array('type' => 'string')),
)));
check('schema reject on save when a property name is unsafe', $unsafe['ok'] === false);

$accepted = LlmScriptStructure::validateAuthorSchema(true, $valid_schema);
check('a valid object schema is accepted', $accepted['ok'] === true);

$flat = LlmScriptStructure::flatten(array(
    'feedback' => 'ok',
    'bestanden' => 'pass',
    'criterion_1' => array('beurteilung' => 'gut'),
    'score' => 2,
    'passed' => true,
    'notes' => array('a', 'b'),
));
check('nested object flattened to parent_child', isset($flat['criterion_1_beurteilung']) && $flat['criterion_1_beurteilung'] === 'gut' && !isset($flat['criterion_1']));
check('numbers and booleans are stored as text', $flat['score'] === '2' && $flat['passed'] === 'true');
check('arrays are stored as JSON text', $flat['notes'] === '["a","b"]');

$parsed = LlmScriptStructure::parseAndValidate(
    "```json\n{\"feedback\":\"ok\",\"bestanden\":\"pass\",\"criterion_1\":{\"beurteilung\":\"gut\"}}\n```",
    $accepted['schema']
);
check('a fenced JSON reply that matches the schema is accepted', $parsed['ok'] === true);

$invalid = LlmScriptStructure::parseAndValidate('{"feedback":"ok","bestanden":"maybe"}', $accepted['schema']);
check('a reply outside the schema enum is rejected', $invalid['ok'] === false);

$calls = 0;
$failed_run = LlmScriptStructure::callUntilValid(
    function () use (&$calls) {
        $calls++;
        return array('content' => 'not json');
    },
    array(array('role' => 'user', 'content' => 'evaluate')),
    $accepted['schema'],
    3
);
check('invalid JSON is retried then failed', $failed_run['ok'] === false && $calls === 3);

$calls = 0;
$retry_messages = array();
$recovered = LlmScriptStructure::callUntilValid(
    function ($messages) use (&$calls, &$retry_messages) {
        $calls++;
        $retry_messages = $messages;
        if ($calls < 3) {
            return array('content' => '{"feedback":"ok"}');
        }
        return array('content' => '{"feedback":"ok","bestanden":"pass"}');
    },
    array(array('role' => 'user', 'content' => 'evaluate')),
    $accepted['schema'],
    3
);
check('a later matching reply succeeds after retries', $recovered['ok'] === true && $calls === 3);
$last_user = '';
foreach ($retry_messages as $message) {
    if (($message['role'] ?? '') === 'user') {
        $last_user = $message['content'];
    }
}
check('the retry tells the model the validation errors', strpos($last_user, 'bestanden') !== false);

$saved = null;
$user_input = new class($saved) {
    private $saved;
    public function __construct(&$saved) { $this->saved = &$saved; }
    public function save_data($by, $table, $data) {
        $this->saved = array('table' => $table, 'data' => $data);
        return true;
    }
};
$transaction = new class {
    const TABLE_SCHEDULED_JOBS = 'scheduledJobs';
    public function add_transaction() { return true; }
};
$service = (new ReflectionClass('LlmScriptService'))->newInstanceWithoutConstructor();
$service_ref = new ReflectionClass('LlmScriptService');
$user_prop = $service_ref->getProperty('user_input');
$user_prop->setValue($service, $user_input);
$tx_prop = $service_ref->getProperty('transaction');
$tx_prop->setValue($service, $transaction);

if (!defined('TRANSACTION_BY_LLM_SCRIPT')) {
    define('TRANSACTION_BY_LLM_SCRIPT', 'by_llm_script');
}
if (!defined('transactionTypes_insert')) {
    define('transactionTypes_insert', 'insert');
}

$columns = LlmScriptStructure::flatten($parsed['data']);
$save_ok = $service->save_llm_results(
    array(
        'result' => true,
        'data' => array_merge(
            array(
                'content' => '{"feedback":"ok","bestanden":"pass"}',
                'model' => 'test-model',
                'tokens_used' => 12,
                'execution_time_ms' => 5,
                'raw_response' => '{}',
                'logged_message_id' => 1,
                'image_count' => 0,
            ),
            $columns
        ),
    ),
    105,
    9,
    'LLM_SCRIPT_test'
);
check('valid JSON is saved as columns', $save_ok === true
    && $saved['data']['content'] === '{"feedback":"ok","bestanden":"pass"}'
    && $saved['data']['feedback'] === 'ok'
    && $saved['data']['bestanden'] === 'pass'
    && $saved['data']['criterion_1_beurteilung'] === 'gut');

$saved = null;
$save_failed = $service->save_llm_results(
    array('result' => false, 'data' => 'Response schema validation failed'),
    105,
    9,
    'LLM_SCRIPT_test'
);
check('a failed schema run saves no result row', $save_failed === false && $saved === null);

echo $failed === 0 ? "passed $total\n" : "failed $failed of $total\n";
exit($failed === 0 ? 0 : 1);
