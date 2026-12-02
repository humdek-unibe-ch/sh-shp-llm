<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for LlmPromptStructureService (Prompts hub v1.12.0).
 *
 * Catalog is a boundary stub. render() is exercised with hand-made tagged
 * layers (data, not logic). describe() covers unsupported paths and a
 * builder that throws.
 *
 * Run: php tests/LlmPromptStructureServiceTest.php
 */

define('LLM_PATH', dirname(__DIR__) . '/server');
$core_server = dirname(LLM_PATH, 3);

foreach (array(
    'GUEST_USER_ID' => 1,
    'PLUGIN_PATH' => '/server/plugins',
    'PLUGIN_SERVER_PATH' => dirname(dirname(LLM_PATH)),
    'transactionTypes_insert' => 'insert',
    'transactionTypes_update' => 'update',
) as $const => $value) {
    if (!defined($const)) {
        define($const, $value);
    }
}

require_once LLM_PATH . '/service/globals.php';
require_once LLM_PATH . '/service/LlmPromptLayers.php';
require_once LLM_PATH . '/service/LlmPromptCatalogService.php';
require_once LLM_PATH . '/service/LlmPromptPlaceholderAnalyzer.php';
require_once LLM_PATH . '/service/LlmLanguageUtility.php';
require_once LLM_PATH . '/service/LlmErrorReporter.php';
require_once LLM_PATH . '/service/LlmPromptStructureService.php';

$GLOBALS['__checks'] = 0;
$GLOBALS['__fails'] = array();

function check($label, $cond)
{
    $GLOBALS['__checks']++;
    if (!$cond) {
        $GLOBALS['__fails'][] = $label;
        echo "FAIL: $label\n";
    } else {
        echo "ok:   $label\n";
    }
}

class StructureTestCatalog
{
    public $prompt = null;
    public $throw = null;

    public function getPrompt($key, $user_id)
    {
        if ($this->throw instanceof Throwable) {
            throw $this->throw;
        }
        return $this->prompt;
    }
}

class StructureTestDb
{
    public function get_global_values()
    {
        return array();
    }
}

class StructureTestServices
{
    public $db;

    public function __construct()
    {
        $this->db = new StructureTestDb();
    }

    public function get_db()
    {
        return $this->db;
    }
}

class StructureTestModel
{
    public $fields = array('wish');
    public $data_config = '';

    public function getInterviewFieldNames()
    {
        return $this->fields;
    }

    public function get_url_params()
    {
        return array();
    }

    public function get_db_field($key, $default = '')
    {
        return $key === 'data_config' ? $this->data_config : $default;
    }

    public function get_global_vars()
    {
        return array();
    }
}

$_SESSION = array('user_language_locale' => 'de-CH');
$log_file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'llm_structure_test_' . getmypid() . '.log';
ini_set('log_errors', '1');
ini_set('error_log', $log_file);
register_shutdown_function(function () use ($log_file) {
    @unlink($log_file);
});

$services = new StructureTestServices();
$catalog = new StructureTestCatalog();
$analyzer = new LlmPromptPlaceholderAnalyzer($services);
$service = new LlmPromptStructureService($services, $catalog, $analyzer);
$model = new StructureTestModel();

$raw_template = "You are a WOOP coach.\nWish: {{wish}}\nMemory: {{memory_text}}";
$interpolated = 'You are a WOOP coach. Wish: admin-wish. Memory: admin-secret-memory';

$prompt = array(
    'key' => 'style_field:88:llm_interview_context:2',
    'content' => $raw_template,
    'sourceType' => LlmPromptCatalogService::SOURCE_STYLE_FIELD,
    'styleName' => 'llmFormLogList',
    'promptSlot' => 'llm_interview_context',
    'ownerId' => 88,
    'orphaned' => false,
    'hostPages' => array(array('id' => 10, 'label' => 'coach')),
);

$layers = array(
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'PROTOCOL TEXT'), LlmPromptLayers::INTERVIEW_PROTOCOL),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => $interpolated), LlmPromptLayers::INTERVIEW_AUTHOR),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => '{"fields":[]}'), LlmPromptLayers::INTERVIEW_FORM_STATE),
    LlmPromptLayers::skipped(
        LlmPromptLayers::INTERVIEW_RECORD_HISTORY,
        'Off: history_log or llm_interview_include_history is off, or there is no saved history yet.'
    ),
    LlmPromptLayers::skipped(
        LlmPromptLayers::INTERVIEW_LAST_COACH,
        'Replayed only while the form conditions are unchanged since that reply.'
    ),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'LANGUAGE RULE de'), LlmPromptLayers::LANGUAGE_RULE),
    LlmPromptLayers::skipped(LlmPromptLayers::INTERVIEW_START, 'First turn only.'),
    LlmPromptLayers::tag(
        array('role' => 'user', 'content' => '⟨participant message⟩'),
        LlmPromptLayers::INTERVIEW_USER_MESSAGE
    ),
);

$out = $service->render($prompt, $layers, $model, 'llmFormLogList');

check('supported', $out['supported'] === true && $out['unsupportedReason'] === null);
check('key and style', $out['key'] === $prompt['key'] && $out['styleName'] === 'llmFormLogList');
check('languageNote mentions de', strpos($out['languageNote'], '(de)') !== false);

$sys = $out['systemBlocks'];
$add = $out['additionalMessages'];
check('systemBlocks numbered from 1', $sys[0]['index'] === 1 && $sys[count($sys) - 1]['index'] === count($sys));
check('additionalMessages numbered from 1', $add[0]['index'] === 1);

$author = null;
foreach ($sys as $b) {
    if (!empty($b['isThisPrompt'])) {
        $author = $b;
        break;
    }
}
check('author block isThisPrompt with raw template', $author !== null
    && $author['content'] === $raw_template
    && $author['id'] === LlmPromptLayers::INTERVIEW_AUTHOR);
check('interpolated author text never appears in JSON', strpos(json_encode($out), 'admin-secret-memory') === false
    && strpos(json_encode($out), $interpolated) === false);

$by_id = array();
foreach (array_merge($sys, $add) as $b) {
    $by_id[$b['id']] = $b;
}
check('record history is skipped', $by_id[LlmPromptLayers::INTERVIEW_RECORD_HISTORY]['status'] === 'skipped');
check('last coach is conditional (not skipped)', $by_id[LlmPromptLayers::INTERVIEW_LAST_COACH]['status'] === 'conditional');
$sys_ids = array_column($sys, 'id');
$add_ids = array_column($add, 'id');
check('skipped last coach goes after the system message as assistant',
    in_array(LlmPromptLayers::INTERVIEW_LAST_COACH, $add_ids, true)
    && !in_array(LlmPromptLayers::INTERVIEW_LAST_COACH, $sys_ids, true)
    && $by_id[LlmPromptLayers::INTERVIEW_LAST_COACH]['role'] === 'assistant');
check('skipped system layers stay system blocks',
    in_array(LlmPromptLayers::INTERVIEW_RECORD_HISTORY, $sys_ids, true)
    && in_array(LlmPromptLayers::INTERVIEW_START, $sys_ids, true)
    && $by_id[LlmPromptLayers::INTERVIEW_RECORD_HISTORY]['role'] === 'system');
check('start instruction is conditional',$by_id[LlmPromptLayers::INTERVIEW_START]['status'] === 'conditional');
check('user message included with null content', $by_id[LlmPromptLayers::INTERVIEW_USER_MESSAGE]['status'] === 'included'
    && $by_id[LlmPromptLayers::INTERVIEW_USER_MESSAGE]['content'] === null
    && $by_id[LlmPromptLayers::INTERVIEW_USER_MESSAGE]['role'] === 'user');
check('form state has example note', $by_id[LlmPromptLayers::INTERVIEW_FORM_STATE]['contentNote'] !== null
    && strpos($by_id[LlmPromptLayers::INTERVIEW_FORM_STATE]['contentNote'], 'empty draft') !== false);

$proto_assets = $by_id[LlmPromptLayers::INTERVIEW_PROTOCOL]['assets'];
check('assets[].promptKey uses buildKey(system,…)', $proto_assets[0]['assetKey'] === 'core.form_interview.system'
    && $proto_assets[0]['promptKey'] === LlmPromptCatalogService::buildKey('system', 0, 'core.form_interview.system', 0));

check('fullTemplate contains raw author text', strpos($out['fullTemplate'], $raw_template) !== false);
check('fullTemplate has runtime mark for form state', strpos($out['fullTemplate'], 'Current form state') !== false
    && strpos($out['fullTemplate'], 'filled per participant at runtime') !== false);
check('fullTemplate omits skipped history', strpos($out['fullTemplate'], 'Record history') === false);
check('fullTemplate lists additional user message', strpos($out['fullTemplate'], '[user] Participant message') !== false);
check('fullTemplate marks conditional additional lines',
    strpos($out['fullTemplate'], '[assistant] Previous coach reply (conditional)') !== false);

$ph = array();
foreach ($out['placeholders'] as $p) {
    $ph[$p['name']] = $p['source'];
}
check('placeholders: wish is form_field', ($ph['wish'] ?? '') === 'form_field');
check('placeholders: memory_text unmapped without data_config', ($ph['memory_text'] ?? '') === 'unmapped');

/* =========================================================================
 * Chat JSON author consolidation
 * ========================================================================= */

$chat_prompt = array(
    'key' => 'style_field:1:conversation_context:2',
    'content' => '[{"role":"system","content":"A"},{"role":"user","content":"Hi"}]',
    'styleName' => 'llmChat',
);
$chat_layers = array(
    LlmPromptLayers::skipped(LlmPromptLayers::CHAT_STRICT_MODE, 'Off'),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'A-interpolated'), LlmPromptLayers::CHAT_AUTHOR),
    LlmPromptLayers::tag(array('role' => 'user', 'content' => 'Hi'), LlmPromptLayers::CHAT_AUTHOR_EXAMPLE),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'B-interpolated'), LlmPromptLayers::CHAT_AUTHOR),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'media'), LlmPromptLayers::CHAT_MEDIA),
);
$extra = array(array('role' => 'user/assistant', '_layer' => LlmPromptLayers::CHAT_HISTORY));
$chat_out = $service->render($chat_prompt, $chat_layers, $model, 'llmChat', $extra);

$author_blocks = array_filter($chat_out['systemBlocks'], function ($b) {
    return !empty($b['isThisPrompt']);
});
check('JSON context: only one author block', count($author_blocks) === 1);
$ab = array_values($author_blocks)[0];
check('JSON context: raw template + contentNote', $ab['content'] === $chat_prompt['content']
    && strpos((string)$ab['contentNote'], 'JSON context') !== false);
check('JSON context: example layers not emitted', !in_array(LlmPromptLayers::CHAT_AUTHOR_EXAMPLE, array_column($chat_out['systemBlocks'], 'id'), true)
    && !in_array(LlmPromptLayers::CHAT_AUTHOR_EXAMPLE, array_column($chat_out['additionalMessages'], 'id'), true));
check('chat history in additionalMessages with null content', $chat_out['additionalMessages'][0]['id'] === LlmPromptLayers::CHAT_HISTORY
    && $chat_out['additionalMessages'][0]['content'] === null
    && strpos((string)$chat_out['additionalMessages'][0]['reason'], '50 messages') !== false);

/* Unlabelled layer */
$u = $service->render($prompt, array(array('role' => 'system', 'content' => 'orphan text')), $model, 'llmFormLogList');
check('unlabelled block', $u['systemBlocks'][0]['label'] === 'Unlabelled block'
    && $u['systemBlocks'][0]['reason'] === 'Not labelled by the builder'
    && $u['systemBlocks'][0]['content'] === 'orphan text');

/* =========================================================================
 * describe(): unsupported paths via catalog stub
 * ========================================================================= */

$catalog->prompt = null;
check('describe null → null', $service->describe('style_field:1:x:1', 7) === null);

$catalog->throw = new InvalidArgumentException('Malformed prompt key');
try {
    $service->describe('bad', 7);
    check('malformed key throws', false);
} catch (InvalidArgumentException $e) {
    check('malformed key throws', $e->getMessage() === 'Malformed prompt key');
}
$catalog->throw = null;

$catalog->prompt = array(
    'key' => 'llm_script:5:script:1',
    'sourceType' => LlmPromptCatalogService::SOURCE_SCRIPT,
    'styleName' => null,
    'content' => 'x',
    'hostPages' => array(),
    'orphaned' => false,
);
$r = $service->describe('llm_script:5:script:1', 7);
check('script unsupported', $r['supported'] === false
    && strpos($r['unsupportedReason'], 'CMS sections') !== false
    && $r['systemBlocks'] === array());

$catalog->prompt = array(
    'key' => 'style_field:9:agentic_chat_context:2',
    'sourceType' => LlmPromptCatalogService::SOURCE_STYLE_FIELD,
    'styleName' => 'agenticChat',
    'promptSlot' => 'agentic_chat_context',
    'ownerId' => 9,
    'content' => 'x',
    'orphaned' => false,
    'hostPages' => array(array('id' => 1, 'label' => 'a')),
);
$r = $service->describe($catalog->prompt['key'], 7);
check('agenticChat unsupported', $r['supported'] === false
    && strpos($r['unsupportedReason'], 'agentic chat backend') !== false);

$catalog->prompt = array(
    'key' => 'style_field:3:llm_interview_context:2',
    'sourceType' => LlmPromptCatalogService::SOURCE_STYLE_FIELD,
    'styleName' => 'llmFormLogList',
    'promptSlot' => 'llm_interview_context',
    'ownerId' => 3,
    'content' => 'x',
    'orphaned' => true,
    'hostPages' => array(),
);
$r = $service->describe($catalog->prompt['key'], 7);
check('orphaned unsupported', $r['supported'] === false
    && strpos($r['unsupportedReason'], 'not on any page') !== false);

/* =========================================================================
 * Feedback forms (llmFormRecord / llmFormLog): render + describeFeedback
 * ========================================================================= */

$feedback_raw = "Summarise {{wish}}.\nMemory: {{memory_text}}";
$feedback_prompt = array(
    'key' => 'style_field:4:llm_context:2',
    'content' => $feedback_raw,
    'sourceType' => LlmPromptCatalogService::SOURCE_STYLE_FIELD,
    'styleName' => 'llmFormRecord',
    'promptSlot' => 'llm_context',
    'ownerId' => 4,
    'orphaned' => false,
    'hostPages' => array(array('id' => 2, 'label' => 'f')),
);

$feedback_layers = array(
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'SCHEMA'), LlmPromptLayers::RESPONSE_SCHEMA),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'admin-interpolated'), LlmPromptLayers::FEEDBACK_AUTHOR),
    LlmPromptLayers::tag(array('role' => 'system', 'content' => 'Answer in de.'), LlmPromptLayers::FEEDBACK_LANGUAGE),
    LlmPromptLayers::skipped(LlmPromptLayers::FEEDBACK_SAFETY, 'No danger keywords configured.'),
    LlmPromptLayers::tag(array('role' => 'user', 'content' => '⟨form answers⟩'), LlmPromptLayers::FEEDBACK_ANSWERS),
);

class StructureFeedbackChildView
{
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function get_name_base() { return $this->name; }
}
class StructureFeedbackChildStyle
{
    private $view;
    public function __construct($name) { $this->view = new StructureFeedbackChildView($name); }
    public function get_view() { return $this->view; }
}
class StructureFeedbackChild
{
    private $style;
    public function __construct($name) { $this->style = new StructureFeedbackChildStyle($name); }
    public function get_style_instance() { return $this->style; }
}
class StructureFeedbackModel
{
    public function get_children()
    {
        return array(new StructureFeedbackChild('wish'));
    }
    public function get_url_params() { return array(); }
    public function get_db_field($key, $default = '') { return $default; }
    public function get_global_vars() { return array(); }
}

$feedback_model = new StructureFeedbackModel();
$fb = $service->render($feedback_prompt, $feedback_layers, $feedback_model, 'llmFormRecord');
check('feedback supported via render', $fb['supported'] === true && $fb['styleName'] === 'llmFormRecord');
$fb_author = null;
foreach ($fb['systemBlocks'] as $b) {
    if (!empty($b['isThisPrompt'])) {
        $fb_author = $b;
        break;
    }
}
check('feedback author is raw template', $fb_author !== null
    && $fb_author['id'] === LlmPromptLayers::FEEDBACK_AUTHOR
    && $fb_author['content'] === $feedback_raw);
check('feedback interpolated text never in JSON', strpos(json_encode($fb), 'admin-interpolated') === false);
$fb_by = array();
foreach (array_merge($fb['systemBlocks'], $fb['additionalMessages']) as $b) {
    $fb_by[$b['id']] = $b;
}
check('feedback safety skipped', $fb_by[LlmPromptLayers::FEEDBACK_SAFETY]['status'] === 'skipped');
check('feedback answers runtime content null', $fb_by[LlmPromptLayers::FEEDBACK_ANSWERS]['status'] === 'included'
    && $fb_by[LlmPromptLayers::FEEDBACK_ANSWERS]['content'] === null
    && $fb_by[LlmPromptLayers::FEEDBACK_ANSWERS]['role'] === 'user');
$fb_note = function (array $keys) use ($fb) {
    foreach (LlmPromptStructureService::withAnswersNote($fb, $keys)['additionalMessages'] as $b) {
        if ($b['id'] === LlmPromptLayers::FEEDBACK_ANSWERS) {
            return (string)$b['reason'];
        }
    }
    return '';
};
check('feedback answers note: no placeholder means empty user message',
    strpos($fb_note(array()), 'the user message is empty') !== false);
check('feedback answers note lists the used fields',
    strpos($fb_note(array('wish', 'memory_text')), 'wish, memory_text') !== false);
check('feedback answers note leaves system blocks alone',
    LlmPromptStructureService::withAnswersNote($fb, array())['systemBlocks'] === $fb['systemBlocks']);
check('feedback fullTemplate has raw author',strpos($fb['fullTemplate'], $feedback_raw) !== false);
check('feedback fullTemplate lists form answers', strpos($fb['fullTemplate'], '[user] Form answers') !== false);
$fb_ph = array();
foreach ($fb['placeholders'] as $p) {
    $fb_ph[$p['name']] = $p['source'];
}
check('feedback placeholders: wish is form_field from children', ($fb_ph['wish'] ?? '') === 'form_field');
check('feedback placeholders: memory_text unmapped', ($fb_ph['memory_text'] ?? '') === 'unmapped');

/* describeFeedback: override to avoid constructing a real LlmFormModel (needs DB) */
class StructureFeedbackService extends LlmPromptStructureService
{
    public $last_style = null;
    protected function describeFeedback(array $prompt, $section_id, $page_id, $style)
    {
        $this->last_style = $style;
        $layers = array(
            LlmPromptLayers::tag(array('role' => 'system', 'content' => 'SCHEMA'), LlmPromptLayers::RESPONSE_SCHEMA),
            LlmPromptLayers::tag(array('role' => 'system', 'content' => 'x'), LlmPromptLayers::FEEDBACK_AUTHOR),
            LlmPromptLayers::skipped(
                LlmPromptLayers::FEEDBACK_LANGUAGE,
                'Off: llm_use_user_language is unchecked or the language is unknown.'
            ),
            LlmPromptLayers::skipped(LlmPromptLayers::FEEDBACK_SAFETY, 'No danger keywords configured.'),
            LlmPromptLayers::tag(array('role' => 'user', 'content' => '⟨form answers⟩'), LlmPromptLayers::FEEDBACK_ANSWERS),
        );
        return $this->render($prompt, $layers, new StructureFeedbackModel(), $style);
    }
}

$fb_svc = new StructureFeedbackService($services, $catalog, $analyzer);
$catalog->prompt = $feedback_prompt;
$r = $fb_svc->describe($feedback_prompt['key'], 7);
check('describe llmFormRecord+llm_context supported', $r['supported'] === true
    && $r['styleName'] === 'llmFormRecord'
    && $fb_svc->last_style === 'llmFormRecord');

$catalog->prompt = array_merge($feedback_prompt, array(
    'key' => 'style_field:5:llm_context:2',
    'styleName' => 'llmFormLog',
    'ownerId' => 5,
));
$r = $fb_svc->describe($catalog->prompt['key'], 7);
check('describe llmFormLog+llm_context supported', $r['supported'] === true
    && $r['styleName'] === 'llmFormLog'
    && $fb_svc->last_style === 'llmFormLog');

/* describeFeedback exception path (real method, boom services) */
file_put_contents($log_file, '');
$catalog->prompt = $feedback_prompt;
$boom_fb = new LlmPromptStructureService(new StructureBoomServices(), $catalog, $analyzer);
$r = $boom_fb->describe($feedback_prompt['key'], 7);
check('feedback builder exception → unsupported', is_array($r) && $r['supported'] === false
    && strpos($r['unsupportedReason'], 'could not be built') !== false);

/* Builder exception: createForStructure fails → describeChat catch → unsupported */
class StructureBoomServices
{
    public function get_db()
    {
        throw new RuntimeException('structure boom: no db');
    }

    public function get_user_input()
    {
        throw new RuntimeException('structure boom: no user_input');
    }

    public function get_router()
    {
        throw new RuntimeException('structure boom: no router');
    }

    public function get_acl()
    {
        throw new RuntimeException('structure boom: no acl');
    }
}

file_put_contents($log_file, '');
$boom_prompt = array(
    'key' => 'style_field:1:conversation_context:2',
    'content' => 'c',
    'sourceType' => LlmPromptCatalogService::SOURCE_STYLE_FIELD,
    'styleName' => 'llmChat',
    'promptSlot' => 'conversation_context',
    'ownerId' => 1,
    'orphaned' => false,
    'hostPages' => array(array('id' => 1, 'label' => 'p')),
);
$catalog->prompt = $boom_prompt;
$boom = new LlmPromptStructureService(new StructureBoomServices(), $catalog, $analyzer);
$r = $boom->describe($boom_prompt['key'], 7);
check('builder exception → unsupported with log hint', is_array($r) && $r['supported'] === false
    && strpos($r['unsupportedReason'], 'could not be built') !== false);
check('builder exception logged', strpos((string)file_get_contents($log_file), 'Prompt structure of section') !== false);

echo "\n" . $GLOBALS['__checks'] . ' checks, ' . count($GLOBALS['__fails']) . " failed\n";
if ($GLOBALS['__fails']) {
    echo "Failed:\n- " . implode("\n- ", $GLOBALS['__fails']) . "\n";
}
exit(count($GLOBALS['__fails']) === 0 ? 0 : 1);
