<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for LlmFormFeedbackPromptBuilder (WP-E): tagged layer order,
 * systemText(), and describeStructure(). Real builder + real LlmResponseService;
 * danger and prompt assets are faked at the I/O boundary.
 *
 * Run: php tests/LlmFormFeedbackPromptBuilderTest.php
 */

$llm_path = dirname(__DIR__) . '/server';

foreach (array(
    'PAGE_LLM_CONFIG' => 'sh_module_llm',
    'LLM_DEFAULT_DANGER_KEYWORDS' => 'kill myself',
    'LLM_DEFAULT_DANGER_BLOCKED_MESSAGE' => 'Please talk to someone you trust.',
    'TRANSACTION_BY_LLM_PLUGIN' => 'by_llm_plugin',
) as $const => $value) {
    if (!defined($const)) {
        define($const, $value);
    }
}

ob_start();
require_once $llm_path . '/service/globals.php';
require_once $llm_path . '/service/LlmFormFeedbackPromptBuilder.php';
ob_end_clean();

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

class FeedbackStubAssets
{
    public function load($key)
    {
        if ($key === 'core.playground.language_suffix') {
            return 'Answer in {{language_code}}.';
        }
        return 'asset:' . $key;
    }
}

class FeedbackStubDanger
{
    private $safety;
    private $keywords;

    public function __construct($safety, $keywords)
    {
        $this->safety = $safety;
        $this->keywords = $keywords;
    }

    public function getCriticalSafetyContext()
    {
        return $this->safety;
    }

    public function getKeywords()
    {
        return $this->keywords;
    }
}

class FeedbackStubModel
{
    private $language;
    private $use_language;
    private $context;

    public function __construct($context, $language = '', $use_language = false)
    {
        $this->context = $context;
        $this->language = $language;
        $this->use_language = $use_language;
    }

    public function getUserLanguage()
    {
        return $this->language;
    }

    public function useUserLanguage()
    {
        return $this->use_language;
    }

    public function getLlmContext()
    {
        return $this->context;
    }

    /**
     * Used by describeStructure → real LlmDangerDetectionService → safety config.
     * A non-empty section list avoids falling through to built-in defaults that need more DB.
     */
    public function getDangerKeywords()
    {
        return 'kill myself';
    }
}

class FeedbackStubCache
{
    public function get($key)
    {
        return false;
    }

    public function set($key, $value, $ttl = 0)
    {
        return true;
    }

    public function clear_cache($type = null, $id = null)
    {
        return true;
    }

    public function generate_key($type, $name = null, $args = array())
    {
        return 'k';
    }
}

class FeedbackStubDb
{
    public function query_db_first($sql, $params = array())
    {
        return null;
    }

    public function query_db($sql, $params = array())
    {
        return array();
    }

    public function get_default_language()
    {
        return 1;
    }

    public function get_cache()
    {
        return new FeedbackStubCache();
    }
}

class FeedbackStubServices
{
    private $db;

    public function __construct()
    {
        $this->db = new FeedbackStubDb();
    }

    public function get_db()
    {
        return $this->db;
    }

    public function get_cache()
    {
        return $this->db->get_cache();
    }
}

/**
 * @param array $layers
 * @return string[] layer id with optional (skipped)
 */
function feedback_layer_ids(array $layers)
{
    $ids = array();
    foreach ($layers as $message) {
        if (!is_array($message) || !isset($message['_layer'])) {
            continue;
        }
        $id = $message['_layer'];
        if (array_key_exists('_skipped', $message)) {
            $id .= '(skipped)';
        }
        $ids[] = $id;
    }
    return $ids;
}

$services = new FeedbackStubServices();
$assets = new FeedbackStubAssets();
$builder = new LlmFormFeedbackPromptBuilder($services, $assets);

echo "== buildLayers order ==\n";

$model_on = new FeedbackStubModel('Context for {{name}}', 'de', true);
$danger_on = new FeedbackStubDanger('[CRITICAL SAFETY]', array('kill myself'));
$layers_on = $builder->buildLayers($model_on, 'Context for Eve', 'Name: Eve', $danger_on);
$ids_on = feedback_layer_ids($layers_on);
check(
    'language on + keywords: layer order',
    $ids_on === array(
        'response.schema',
        'feedback.author',
        'feedback.language',
        'feedback.safety',
        'feedback.answers',
    )
);
check('language on: author content', $layers_on[1]['content'] === 'Context for Eve');
check('language on: language content', $layers_on[2]['content'] === 'Answer in de.');
check('language on: safety content', $layers_on[3]['content'] === '[CRITICAL SAFETY]');
check('language on: user content', $layers_on[4]['content'] === 'Name: Eve');
check(
    'language on: systemText joins author+language+safety',
    LlmFormFeedbackPromptBuilder::systemText($layers_on) === "Context for Eve\n\nAnswer in de.\n\n[CRITICAL SAFETY]"
);

$merged_on = LlmSystemMessages::merge($layers_on);
check('language on: merge has 2 messages', count($merged_on) === 2 && $merged_on[1]['content'] === 'Name: Eve');
check(
    'language on: merged system contains author, language, safety (schema first)',
    strpos($merged_on[0]['content'], 'Context for Eve') !== false
    && strpos($merged_on[0]['content'], 'Answer in de.') !== false
    && strpos($merged_on[0]['content'], '[CRITICAL SAFETY]') !== false
    && strpos($merged_on[0]['content'], 'Context for Eve') > 0
);

$model_off = new FeedbackStubModel('Context for Eve', '', false);
$layers_off = $builder->buildLayers($model_off, 'Context for Eve', 'Name: Eve', $danger_on);
$ids_off = feedback_layer_ids($layers_off);
check(
    'language off: layer order with skipped language',
    $ids_off === array(
        'response.schema',
        'feedback.author',
        'feedback.language(skipped)',
        'feedback.safety',
        'feedback.answers',
    )
);
check(
    'language off: systemText has no language suffix',
    LlmFormFeedbackPromptBuilder::systemText($layers_off) === "Context for Eve\n\n[CRITICAL SAFETY]"
);

$danger_none = new FeedbackStubDanger(null, array());
$layers_none = $builder->buildLayers($model_off, 'Context for Eve', 'Name: Eve', $danger_none);
$ids_none = feedback_layer_ids($layers_none);
check(
    'no keywords: layer order with skipped language+safety',
    $ids_none === array(
        'response.schema',
        'feedback.author',
        'feedback.language(skipped)',
        'feedback.safety(skipped)',
        'feedback.answers',
    )
);
check(
    'no keywords: systemText is author only',
    LlmFormFeedbackPromptBuilder::systemText($layers_none) === 'Context for Eve'
);

echo "\n== describeStructure ==\n";

// Real danger path: empty section keywords + empty globals → built-in defaults → safety included.
$html_context = '<p>Raw <strong>template</strong> for {{name}}</p>';
$model_struct = new FeedbackStubModel($html_context, '', false);
$struct = $builder->describeStructure($model_struct);
$ids_struct = feedback_layer_ids($struct);
check('describeStructure: starts with response.schema', $ids_struct[0] === 'response.schema');
check('describeStructure: has feedback.author', in_array('feedback.author', $ids_struct, true));
check(
    'describeStructure: language skipped when off',
    in_array('feedback.language(skipped)', $ids_struct, true)
);
check('describeStructure: has feedback.answers', in_array('feedback.answers', $ids_struct, true));

$author = null;
$user = null;
foreach ($struct as $message) {
    if (!is_array($message)) {
        continue;
    }
    if (isset($message['_layer']) && $message['_layer'] === LlmPromptLayers::FEEDBACK_AUTHOR
        && !array_key_exists('_skipped', $message)
    ) {
        $author = $message['content'];
    }
    if (isset($message['_layer']) && $message['_layer'] === LlmPromptLayers::FEEDBACK_ANSWERS) {
        $user = $message['content'];
    }
}
check(
    'describeStructure: author is strip_tags of raw context (no interpolation)',
    $author === strip_tags($html_context)
);
check('describeStructure: user placeholder', $user === '⟨form answers⟩');

echo "\n";
$failed = count($GLOBALS['__fails']);
if ($failed === 0) {
    echo "ALL PASSED ({$GLOBALS['__checks']} checks)\n";
} else {
    echo "$failed FAILED of {$GLOBALS['__checks']} checks:\n";
    foreach ($GLOBALS['__fails'] as $label) {
        echo " - $label\n";
    }
}
if (function_exists('uopz_allow_exit')) {
    uopz_allow_exit(true);
}
exit($failed === 0 ? 0 : 1);
