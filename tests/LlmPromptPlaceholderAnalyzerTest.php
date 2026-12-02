<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Standalone tests for LlmPromptPlaceholderAnalyzer (Prompts hub v1.12.0).
 *
 * Real analyzer; fake model (field values + field names) and a DB fake for
 * get_global_values(). No bootstrap, no MySQL.
 *
 * Run: php tests/LlmPromptPlaceholderAnalyzerTest.php
 */

require_once __DIR__ . '/../server/service/LlmPromptPlaceholderAnalyzer.php';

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

class PlaceholderAnalyzerFakeDb
{
    public $globals = array();

    public function get_global_values()
    {
        return $this->globals;
    }
}

class PlaceholderAnalyzerFakeServices
{
    public $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function get_db()
    {
        return $this->db;
    }
}

class PlaceholderAnalyzerFakeModel
{
    public $fields = array();
    public $url_params = array();
    public $data_config = '';
    public $global_vars = array();

    public function getInterviewFieldNames()
    {
        return $this->fields;
    }

    public function get_url_params()
    {
        return $this->url_params;
    }

    public function get_db_field($key, $default = '')
    {
        return $key === 'data_config' ? $this->data_config : $default;
    }

    public function get_global_vars()
    {
        return $this->global_vars;
    }
}

$db = new PlaceholderAnalyzerFakeDb();
$services = new PlaceholderAnalyzerFakeServices($db);
$analyzer = new LlmPromptPlaceholderAnalyzer($services);
$model = new PlaceholderAnalyzerFakeModel();

/* =========================================================================
 * Extraction: order, uniqueness, spacing
 * ========================================================================= */

$model->fields = array('wish', 'outcome');
$r = $analyzer->analyze('Hello {{wish}} and {{ outcome }} then {{wish}} again', $model, 'llmFormLogList');
check('unique names keep first-use order', array_column($r, 'name') === array('wish', 'outcome'));
check('spaced {{ name }} is trimmed', $r[1]['name'] === 'outcome' && $r[1]['source'] === 'form_field');

$r = $analyzer->analyze('No placeholders here', $model, 'llmFormLogList');
check('no placeholders → empty list', $r === array());

/* =========================================================================
 * Sources and priority (form_field > url_param > data_config > global > unmapped)
 * ========================================================================= */

$model = new PlaceholderAnalyzerFakeModel();
$model->fields = array('goal');
$model->url_params = array('module_id' => 'm1');
$model->data_config = json_encode(array(
    array(
        'table' => 'llm_memory',
        'retrieve' => 'last',
        'fields' => array(
            array('field_name' => 'memory_text', 'field_holder' => 'memory_text', 'not_found_text' => ''),
        ),
    ),
));
$model->global_vars = array('project_name' => 'Demo');
$db->globals = array('site_title' => 'SelfHelp');

$template = '{{goal}} {{__module_id__}} {{memory_text}} {{project_name}} {{site_title}} {{unknown_x}}';
$r = $analyzer->analyze($template, $model, 'llmFormLogList');
$by = array();
foreach ($r as $row) {
    $by[$row['name']] = $row;
}

check('form_field', $by['goal']['source'] === 'form_field' && $by['goal']['detail'] === 'Form field');
check('url_param uses {{__name__}} form', $by['__module_id__']['source'] === 'url_param');
check('data_config field_holder', $by['memory_text']['source'] === 'data_config'
    && $by['memory_text']['detail'] === 'data_config: table llm_memory');
check('global from model get_global_vars', $by['project_name']['source'] === 'global');
check('global from db get_global_values', $by['site_title']['source'] === 'global');
check('unmapped detail', $by['unknown_x']['source'] === 'unmapped'
    && strpos($by['unknown_x']['detail'], 'sent as raw text') !== false);

/* form_field wins over data_config for the same name */
$model->fields = array('memory_text');
$r = $analyzer->analyze('{{memory_text}}', $model, 'llmFormLogList');
check('form_field beats data_config', $r[0]['source'] === 'form_field');

/* =========================================================================
 * WOOP: {{memory_text}} with / without field_holder mapping
 * ========================================================================= */

$model = new PlaceholderAnalyzerFakeModel();
$model->data_config = json_encode(array(
    array(
        'table' => 'llm_memory',
        'retrieve' => 'last',
        'fields' => array(
            array('field_name' => 'memory_text', 'field_holder' => 'reflection_memory', 'not_found_text' => ''),
        ),
    ),
));
$r = $analyzer->analyze('Use {{memory_text}} please', $model, 'llmFormLogList');
check('WOOP: reflection_memory mapping leaves memory_text unmapped', $r[0]['name'] === 'memory_text' && $r[0]['source'] === 'unmapped');

$model->data_config = json_encode(array(
    array(
        'table' => 'llm_memory',
        'retrieve' => 'last',
        'fields' => array(
            array('field_name' => 'memory_text', 'field_holder' => 'memory_text', 'not_found_text' => ''),
        ),
    ),
));
$r = $analyzer->analyze('Use {{memory_text}} please', $model, 'llmFormLogList');
check('WOOP: field_holder memory_text → data_config', $r[0]['source'] === 'data_config');

/* =========================================================================
 * data_config: scope, JSON retrieve, all_fields
 * ========================================================================= */

$model = new PlaceholderAnalyzerFakeModel();
$model->data_config = json_encode(array(
    array(
        'table' => 'answers',
        'scope' => 'woop',
        'retrieve' => 'last',
        'fields' => array(
            array('field_name' => 'wish', 'field_holder' => 'wish', 'not_found_text' => ''),
        ),
    ),
    array(
        'table' => 'llm_memory',
        'scope' => 'mem',
        'retrieve' => 'JSON',
    ),
    array(
        'table' => 'other',
        'scope' => 'ext',
        'retrieve' => 'last',
        'all_fields' => true,
    ),
));
$r = $analyzer->analyze('{{woop.wish}} {{mem.llm_memory}} {{ext.col_a}} {{nope}}', $model, 'llmFormLogList');
$by = array();
foreach ($r as $row) {
    $by[$row['name']] = $row['source'];
}
check('scoped field_holder', $by['woop.wish'] === 'data_config');
check('retrieve JSON → scope.table', $by['mem.llm_memory'] === 'data_config');
check('all_fields matches scope prefix', $by['ext.col_a'] === 'data_config');
check('unrelated stays unmapped', $by['nope'] === 'unmapped');

$model->data_config = json_encode(array(
    array('table' => 'wide', 'retrieve' => 'last', 'all_fields' => true),
));
$r = $analyzer->analyze('{{anything}}', $model, 'llmFormLogList');
check('all_fields without scope matches any name', $r[0]['source'] === 'data_config');

/* data_config as array (already decoded) */
$model->data_config = array(
    array(
        'table' => 't',
        'fields' => array(array('field_name' => 'a', 'field_holder' => 'holder_a', 'not_found_text' => '')),
        'retrieve' => 'last',
    ),
);
$r = $analyzer->analyze('{{holder_a}}', $model, 'llmFormLogList');
check('data_config array value works', $r[0]['source'] === 'data_config');

/* =========================================================================
 * Feedback forms: form_field from get_children() walk (not getInterviewFieldNames)
 * ========================================================================= */

class PlaceholderFeedbackView
{
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function get_name_base() { return $this->name; }
}
class PlaceholderFeedbackStyle
{
    private $view;
    public function __construct($name) { $this->view = new PlaceholderFeedbackView($name); }
    public function get_view() { return $this->view; }
}
class PlaceholderFeedbackChild
{
    private $style;
    public function __construct($name) { $this->style = new PlaceholderFeedbackStyle($name); }
    public function get_style_instance() { return $this->style; }
}
class PlaceholderFeedbackModel
{
    public $data_config = '';
    public $url_params = array();
    public $global_vars = array();
    public $children = array();

    public function get_children() { return $this->children; }
    public function get_url_params() { return $this->url_params; }
    public function get_db_field($key, $default = '')
    {
        return $key === 'data_config' ? $this->data_config : $default;
    }
    public function get_global_vars() { return $this->global_vars; }
}

$fb_model = new PlaceholderFeedbackModel();
$fb_model->children = array(
    new PlaceholderFeedbackChild('wish'),
    new PlaceholderFeedbackChild('outcome'),
);
$r = $analyzer->analyze('{{wish}} {{memory_text}} {{outcome}}', $fb_model, 'llmFormRecord');
$by = array();
foreach ($r as $row) {
    $by[$row['name']] = $row['source'];
}
check('feedback llmFormRecord: wish form_field from children', $by['wish'] === 'form_field');
check('feedback llmFormRecord: outcome form_field from children', $by['outcome'] === 'form_field');
check('feedback llmFormRecord: memory_text unmapped', $by['memory_text'] === 'unmapped');

$r = $analyzer->analyze('{{wish}}', $fb_model, 'llmFormLog');
check('feedback llmFormLog: wish form_field from children', $r[0]['source'] === 'form_field');

echo "\n" . $GLOBALS['__checks'] . ' checks, ' . count($GLOBALS['__fails']) . " failed\n";
exit(count($GLOBALS['__fails']) === 0 ? 0 : 1);
