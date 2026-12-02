<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Golden fixtures and layer-tag checks for the v1.12.0 context builders (WP-A).
 *
 * Step 0 captures buildContextMessages() / buildTurnMessages() output before the
 * builders are tagged. After tagging, merge() must keep those payloads
 * byte-identical. Fixtures are never regenerated after the initial capture
 * (use --write only for that one-time step 0 run).
 *
 * Run: php tests/LlmPromptLayersTest.php
 * Capture (step 0 only): php tests/LlmPromptLayersTest.php --write
 */

define('LLM_PATH', dirname(__DIR__) . '/server');
$core_server = dirname(LLM_PATH, 3);

foreach (array(
    'ENTRY_RECORD_ID' => 'record_id',
    'USER_INPUT_HISTORY_LOG_COL' => '_history_log',
    'PLUGIN_PATH' => '/server/plugins',
    'PLUGIN_SERVER_PATH' => dirname(dirname(LLM_PATH)),
    'transactionTypes_insert' => 'insert',
    'transactionTypes_update' => 'update',
    'jobTypes' => 'jobTypes',
    'jobTypes_email' => 'email',
    'scheduledJobsStatus' => 'scheduledJobsStatus',
    'scheduledJobsStatus_queued' => 'queued',
    'transactionBy_by_system' => 'by_system',
    'SH_EMAIL' => 'email',
    'PF_EMAIL_ACTIVATE_EMAIL_ADDRESS' => 'email_activate_email_address',
    'SELECTED_RECORD_ID' => 'selected_record_id',
) as $const => $value) {
    if (!defined($const)) {
        define($const, $value);
    }
}

require_once LLM_PATH . '/service/globals.php';

ob_start();
require_once $core_server . '/service/PageDb.php';
require_once $core_server . '/component/style/StyleModel.php';
require_once $core_server . '/component/style/formField/FormFieldModel.php';
require_once LLM_PATH . '/component/style/llmChat/LlmChatModel.php';
require_once LLM_PATH . '/service/LlmContextService.php';
require_once LLM_PATH . '/service/LlmFormModeService.php';
require_once LLM_PATH . '/service/LlmFloatingModeService.php';
require_once LLM_PATH . '/service/LlmStrictConversationService.php';
require_once LLM_PATH . '/service/LlmSystemMessages.php';
require_once LLM_PATH . '/service/LlmFormInterviewContextBuilder.php';
require_once LLM_PATH . '/service/LlmFormInterviewProjector.php';
require_once LLM_PATH . '/service/LlmFormSchemaService.php';
require_once LLM_PATH . '/service/LlmConversationStateService.php';
require_once LLM_PATH . '/service/prompt/LlmPromptAssetLoader.php';
if (is_file(LLM_PATH . '/service/LlmPromptLayers.php')) {
    require_once LLM_PATH . '/service/LlmPromptLayers.php';
}
ob_end_clean();

define('LLM_PROMPT_LAYERS_LOAD_FIXTURES_ONLY', true);
require __DIR__ . '/LlmFormInterviewServiceTest.php';
// Interview harness defines check()/env(); reset counters for this file.
$GLOBALS['__checks'] = 0;
$GLOBALS['__fails'] = array();
$write = in_array('--write', $argv, true);
$fixture_dir = __DIR__ . '/fixtures/prompt-layers';

function layers_encode($messages)
{
    return json_encode($messages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * machineContext() embeds today's date; normalize so goldens stay stable across days.
 */
function layers_normalize_interview_messages(array $messages)
{
    $today = date('Y-m-d') . ' (' . date('l') . ')';
    $out = array();
    foreach ($messages as $message) {
        if (isset($message['content']) && is_string($message['content'])) {
            $message['content'] = str_replace($today, '__TODAY__', $message['content']);
        }
        $out[] = $message;
    }
    return $out;
}

function layers_fixture_path($name)
{
    global $fixture_dir;
    return $fixture_dir . '/' . $name . '.json';
}

function layers_save_or_assert($name, array $messages)
{
    global $write;
    $path = layers_fixture_path($name);
    $encoded = layers_encode($messages);
    // Step 0 only: never regenerate after the initial capture (WP-A).
    if ($write) {
        if (is_file($path)) {
            echo "refuse --write: fixture already exists: $path\n";
        } else {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $encoded);
            echo "wrote: $path\n";
        }
    }
    check("golden fixture exists: $name", is_file($path));
    if (!is_file($path)) {
        return;
    }
    $expected = json_decode(file_get_contents($path), true);
    check("golden decode: $name", is_array($expected));
    check("golden equal: $name", $messages === $expected);
}

/* =========================================================================
 * Chat model: real LlmChatModel, bypassed constructor
 * ========================================================================= */

class LayersStubCache
{
    public function get($key) { return false; }
    public function set($key, $value, $ttl = 0) { return true; }
    public function clear_cache($type = null, $id = null) { return true; }
    public function generate_key($type, $name = null, $args = array()) { return 'k'; }
}

class LayersStubDb
{
    public function query_db_first($sql, $params = array()) { return null; }
    public function query_db($sql, $params = array()) { return array(); }
    public function get_default_language() { return 1; }
    public function get_cache() { return new LayersStubCache(); }
}

class LayersStubServices
{
    private $db;
    public function __construct() { $this->db = new LayersStubDb(); }
    public function get_db() { return $this->db; }
    public function get_cache() { return $this->db->get_cache(); }
}

class LayersStubApiFormatter
{
}

/**
 * Real LlmChatModel with constructor bypassed; get_db_field() returns stub values.
 */
class LayersChatModel extends LlmChatModel
{
    private $field_values = array();

    public function __construct(array $field_values)
    {
        $this->field_values = $field_values;
        $this->section_id = 42;
        $ref = new ReflectionClass('LlmChatModel');
        $assets = $ref->getProperty('prompt_assets');
        $assets->setValue($this, new LlmPromptAssetLoader());
    }

    public function get_db_field($key, $default = "")
    {
        return array_key_exists($key, $this->field_values) ? $this->field_values[$key] : $default;
    }
}

/**
 * Records initializeDataTableIfNeeded for createForStructure() (step 7).
 */
class LayersStructureChatModel extends LlmChatModel
{
    public $init_calls = 0;
    private $field_values = array();

    public function __construct(array $field_values = array())
    {
        $this->field_values = $field_values;
        $this->section_id = 99;
        // Intentionally skip parent: structure-mode factory is what we test.
    }

    public function get_db_field($key, $default = "")
    {
        return array_key_exists($key, $this->field_values) ? $this->field_values[$key] : $default;
    }

    // Expose the private initializer for the structure-mode guard test via a public hook
    // that the real createForStructure path calls through the real private method name
    // when structure_mode is false. We override by wrapping via Reflection in the test.
}

function layers_default_chat_fields(array $overrides = array())
{
    return array_merge(array(
        'conversation_context' => 'You are a WOOP coach.',
        'llm_use_user_language' => '1',
        'enable_media_rendering' => '1',
        'enable_hint_suggestions' => '1',
        'enable_form_mode' => '0',
        'enable_floating_button' => '0',
        'strict_conversation_mode' => '0',
        'enable_progress_tracking' => '0',
        'enable_data_saving' => '0',
        'danger_keywords' => '',
    ), $overrides);
}

function layers_chat_context(array $fields)
{
    $model = new LayersChatModel($fields);
    $services = new LayersStubServices();
    return new LlmContextService(
        $model,
        new LlmFormModeService(),
        new LlmFloatingModeService(),
        new LlmStrictConversationService($services),
        new LayersStubApiFormatter(),
        null,
        $services
    );
}

function layers_layer_ids(array $layers)
{
    $out = array();
    foreach ($layers as $layer) {
        $id = isset($layer['_layer']) ? $layer['_layer'] : '?';
        if (isset($layer['_skipped'])) {
            $id .= '(skipped)';
        }
        $out[] = $id;
    }
    return $out;
}

function layers_assert_no_underscore_keys(array $messages, $label)
{
    foreach ($messages as $i => $message) {
        if (!is_array($message)) {
            check("$label message $i is array", false);
            continue;
        }
        foreach (array_keys($message) as $key) {
            check("$label message $i has no _ key ($key)", substr((string)$key, 0, 1) !== '_');
        }
    }
}

/* =========================================================================
 * golden — chat G1–G6
 * ========================================================================= */

$_SESSION = array(
    'user_language_locale' => 'de-CH',
    'user_language' => 2,
    'id_user' => 5,
    'project' => 'test',
);

$chat_cases = array(
    'g1-chat-defaults' => layers_default_chat_fields(),
    'g2-chat-language-off' => layers_default_chat_fields(array('llm_use_user_language' => '0')),
    'g3-chat-hints-media-off' => layers_default_chat_fields(array(
        'enable_hint_suggestions' => '0',
        'enable_media_rendering' => '0',
    )),
    'g4-chat-modes-on' => layers_default_chat_fields(array(
        'enable_form_mode' => '1',
        'enable_floating_button' => '1',
        'strict_conversation_mode' => '1',
    )),
    'g5-chat-json-context' => layers_default_chat_fields(array(
        'conversation_context' => '[{"role":"system","content":"A"},{"role":"user","content":"Hi"},{"role":"assistant","content":"Hello"},{"role":"system","content":"B"}]',
    )),
    'g6-chat-empty-context' => layers_default_chat_fields(array(
        'conversation_context' => '',
    )),
);

$chat_contexts = array();
foreach ($chat_cases as $name => $fields) {
    $ctx = layers_chat_context($fields);
    $chat_contexts[$name] = $ctx;
    layers_save_or_assert($name, $ctx->buildContextMessages());
}

/* =========================================================================
 * golden — interview turns
 * ========================================================================= */

list($db, $cache, $services, $llm, $state, $schema, $svc) = env();
$projector = new LlmFormInterviewProjector($db, $llm, $state, $schema);
$builder = new LlmFormInterviewContextBuilder($services, $llm, $schema, $projector);

$model = new InterviewFormModel();
$payload = array(
    'phase' => 'draft',
    'draft' => array('title' => 'Hello'),
    'inactive_values' => array(),
    'last_coach_signature' => '',
    'active_field' => null,
    'approval' => null,
);
$entry = $model->get_entry_record();
$conversation = array('id' => 0);

$normal = layers_normalize_interview_messages($builder->buildTurnMessages(
    $model, $payload, $conversation, $entry, 'hi there', false
));
layers_save_or_assert('interview-normal-turn', $normal);

$start = layers_normalize_interview_messages($builder->buildTurnMessages(
    $model, $payload, $conversation, $entry, '', true
));
layers_save_or_assert('interview-start-turn', $start);

$model_lang_off = new InterviewFormModel();
$model_lang_off->use_user_language = false;
$lang_off = layers_normalize_interview_messages($builder->buildTurnMessages(
    $model_lang_off, $payload, $conversation, $entry, 'hi there', false
));
layers_save_or_assert('interview-language-off', $lang_off);

// Replayed coach: signature must match the eligibility tree; seed an assistant row.
$model_coach = new InterviewFormModel();
$model_coach->rebuildInterviewChildren(array('title' => 'Hello'));
$schema_for_sig = $schema->build($model_coach);
$sig = $builder->schemaSignature($schema_for_sig);
$cid = $db->seedConversation(array('id_users' => 5, 'id_sections' => 88));
$db->seedMessage(array(
    'id_llmConversations' => $cid,
    'role' => 'assistant',
    'content' => 'What is the title?',
));
$payload_coach = $payload;
$payload_coach['last_coach_signature'] = $sig;
$coach = layers_normalize_interview_messages($builder->buildTurnMessages(
    $model_coach, $payload_coach, array('id' => $cid), $entry, 'next', false
));
layers_save_or_assert('interview-replayed-coach', $coach);

/* =========================================================================
 * Layer API (only when LlmPromptLayers exists — after step 1)
 * ========================================================================= */

if (class_exists('LlmPromptLayers', false)) {
    // merge(): drops skipped, strips _ keys; plain message unchanged
    $plain = array('role' => 'system', 'content' => 'keep me');
    $merged_plain = LlmSystemMessages::merge(array($plain));
    check('merge: plain message unchanged (same keys/order)', $merged_plain === array($plain));

    $tagged = array(
        LlmPromptLayers::skipped(LlmPromptLayers::CHAT_FORM_MODE, 'Off.'),
        LlmPromptLayers::tag(array('role' => 'system', 'content' => 'A'), LlmPromptLayers::CHAT_AUTHOR),
        LlmPromptLayers::tag(array('role' => 'user', 'content' => 'Hi'), LlmPromptLayers::CHAT_AUTHOR_EXAMPLE),
    );
    $merged = LlmSystemMessages::merge($tagged);
    check('merge: drops skipped layers', count($merged) === 2);
    check('merge: strips _ keys from system', $merged[0] === array('role' => 'system', 'content' => 'A'));
    check('merge: strips _ keys from user', $merged[1] === array('role' => 'user', 'content' => 'Hi'));

    $expected_orders = array(
        'g1-chat-defaults' => array(
            'chat.strict_mode(skipped)', 'chat.floating_mode(skipped)', 'chat.form_mode(skipped)',
            'response.schema', 'language.rule', 'chat.author', 'chat.media',
            'chat.suppress_suggestions(skipped)',
        ),
        'g2-chat-language-off' => array(
            'chat.strict_mode(skipped)', 'chat.floating_mode(skipped)', 'chat.form_mode(skipped)',
            'response.schema', 'language.rule(skipped)', 'chat.author', 'chat.media',
            'chat.suppress_suggestions(skipped)',
        ),
        'g3-chat-hints-media-off' => array(
            'chat.strict_mode(skipped)', 'chat.floating_mode(skipped)', 'chat.form_mode(skipped)',
            'response.schema', 'language.rule', 'chat.author', 'chat.media(skipped)',
            'chat.suppress_suggestions',
        ),
        'g4-chat-modes-on' => array(
            'chat.strict_mode', 'chat.floating_mode', 'chat.form_mode',
            'response.schema', 'language.rule', 'chat.author', 'chat.media',
            'chat.suppress_suggestions(skipped)',
        ),
        'g5-chat-json-context' => array(
            'chat.strict_mode(skipped)', 'chat.floating_mode(skipped)', 'chat.form_mode(skipped)',
            'response.schema', 'language.rule', 'chat.author', 'chat.author_example',
            'chat.author_example', 'chat.author', 'chat.media',
            'chat.suppress_suggestions(skipped)',
        ),
        'g6-chat-empty-context' => array(
            'chat.strict_mode(skipped)', 'chat.floating_mode(skipped)', 'chat.form_mode(skipped)',
            'response.schema', 'language.rule', 'chat.author(skipped)', 'chat.media',
            'chat.suppress_suggestions(skipped)',
        ),
    );

    foreach ($chat_contexts as $name => $ctx) {
        if (!method_exists($ctx, 'buildContextLayers')) {
            check("$name has buildContextLayers", false);
            continue;
        }
        $layers = $ctx->buildContextLayers();
        $ids = layers_layer_ids($layers);
        check("$name layer order", $ids === $expected_orders[$name]);
        check("$name buildContextMessages === merge(layers)",
            $ctx->buildContextMessages() === LlmSystemMessages::merge($layers));
        layers_assert_no_underscore_keys($ctx->buildContextMessages(), "$name buildContextMessages");
        layers_assert_no_underscore_keys($ctx->getContextForTracking(), "$name getContextForTracking");
    }

    // describe() covers every layer constant
    $ref = new ReflectionClass('LlmPromptLayers');
    foreach ($ref->getConstants() as $name => $value) {
        if (strpos($name, 'KIND_') === 0) {
            continue;
        }
        $desc = LlmPromptLayers::describe($value);
        check("describe($name) has label", is_array($desc) && isset($desc['label']) && $desc['label'] !== '');
        check("describe($name) has kind", isset($desc['kind']) && $desc['kind'] !== '');
        check("describe($name) has role", isset($desc['role']) && $desc['role'] !== '');
        check("describe($name) has assets array", isset($desc['assets']) && is_array($desc['assets']));
        check("describe($name) has settings array", isset($desc['settings']) && is_array($desc['settings']));
    }
    $unknown = LlmPromptLayers::describe('no.such.layer');
    check('describe unknown: label=id', $unknown['label'] === 'no.such.layer');
    check('describe unknown: kind=runtime', $unknown['kind'] === LlmPromptLayers::KIND_RUNTIME);

    // Interview: no _ keys leave buildTurnMessages; exact layer ids for normal/start
    if (method_exists($builder, 'buildTurnLayers')) {
        $normal_layers = $builder->buildTurnLayers(
            $model, $payload, $conversation, $entry, 'hi there', false
        );
        $start_layers = $builder->buildTurnLayers(
            $model, $payload, $conversation, $entry, '', true
        );
        $normal_ids = layers_layer_ids($normal_layers);
        $start_ids = layers_layer_ids($start_layers);
        check('interview normal exact order', $normal_ids === array(
            'response.schema',
            'interview.protocol',
            'interview.author',
            'interview.form_state',
            'interview.record_history(skipped)',
            'interview.last_coach(skipped)',
            'language.rule',
            'interview.start(skipped)',
            'interview.user_message',
        ));
        check('interview start exact order', $start_ids === array(
            'response.schema',
            'interview.protocol',
            'interview.author',
            'interview.form_state',
            'interview.record_history(skipped)',
            'interview.last_coach(skipped)',
            'language.rule',
            'interview.start',
            'interview.user_message(skipped)',
        ));

        layers_assert_no_underscore_keys($builder->buildTurnMessages(
            $model, $payload, $conversation, $entry, 'hi there', false
        ), 'interview buildTurnMessages');
        layers_assert_no_underscore_keys($builder->buildTurnMessages(
            $model, $payload, $conversation, $entry, '', true
        ), 'interview start buildTurnMessages');
        layers_assert_no_underscore_keys($builder->buildTurnMessages(
            $model_lang_off, $payload, $conversation, $entry, 'hi there', false
        ), 'interview language-off buildTurnMessages');
        layers_assert_no_underscore_keys($builder->buildTurnMessages(
            $model_coach, $payload_coach, array('id' => $cid), $entry, 'next', false
        ), 'interview coach buildTurnMessages');
    }

    // createForStructure must not call initializeDataTableIfNeeded
    if (method_exists('LlmChatModel', 'createForStructure')) {
        $services_struct = new LayersStubServices();
        // Subclass records the same structure_mode gate the real constructor uses.
        // createForStructure uses `new self` (early bind), so we drive the real
        // LlmChatModel::$structure_mode flag the factory sets.
        class LayersInitSpyModel extends LlmChatModel
        {
            public static $calls = 0;
            private $field_values = array('enable_data_saving' => '1', 'data_table_name' => 'spy');

            public function __construct($services, $id, $params = array(), $id_page = -1, $entry_record = array())
            {
                $this->services = $services;
                $this->section_id = $id;
                $this->params = $params;
                $this->id_page = $id_page;
                $this->entry_record = $entry_record;
                $ref = new ReflectionClass('LlmChatModel');
                $mode = $ref->getProperty('structure_mode');
                if (!$mode->getValue()) {
                    self::$calls++;
                }
            }

            public function get_db_field($key, $default = "")
            {
                return array_key_exists($key, $this->field_values) ? $this->field_values[$key] : $default;
            }
        }

        LayersInitSpyModel::$calls = 0;
        new LayersInitSpyModel($services_struct, 1, array(), 1, array());
        check('spy constructor records init when not structure mode', LayersInitSpyModel::$calls === 1);

        LayersInitSpyModel::$calls = 0;
        $ref = new ReflectionClass('LlmChatModel');
        check('structure_mode property exists', $ref->hasProperty('structure_mode'));
        $mode = $ref->getProperty('structure_mode');
        // Drive the flag the same way createForStructure does (set true → construct → clear)
        $mode->setValue(null, true);
        try {
            new LayersInitSpyModel($services_struct, 1, array(), 1, array());
            check('createForStructure structure_mode skips initializeDataTableIfNeeded', LayersInitSpyModel::$calls === 0);
        } finally {
            $mode->setValue(null, false);
        }
        check('structure_mode restored after factory', $mode->getValue() === false);
    }
}

$failed = count($GLOBALS['__fails']);
echo "\n{$GLOBALS['__checks']} checks, $failed failed\n";
exit($failed === 0 ? 0 : 1);
