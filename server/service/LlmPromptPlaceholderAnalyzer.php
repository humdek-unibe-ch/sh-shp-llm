<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Where each {{placeholder}} of an author template gets its value, for the Prompts hub (v1.12.0).
 * A placeholder that nothing in the section provides is sent to the LLM as raw text — the cause of
 * a "{{memory_text}}" in a real request. Reads the section's configuration only, never participant data.
 */
class LlmPromptPlaceholderAnalyzer
{
    /** @var object|null SelfHelp services (for get_global_values) */
    private $services;

    /**
     * @param object|null $services SelfHelp services container
     */
    public function __construct($services = null)
    {
        $this->services = $services;
    }

    /**
     * @param string $template Author template
     * @param object|null $model Section model (field names, url params, data_config, globals)
     * @param string|null $style Style name (interview vs feedback forms)
     * @return array<int, array{name:string, source:string, detail:string}> In order of first use, unique
     */
    public function analyze($template, $model, $style)
    {
        $names = $this->extractNames((string)$template);
        if ($names === array()) {
            return array();
        }

        $form_fields = $this->formFieldSet($model, $style);
        $url_params = $this->urlParamPlaceholderSet($model);
        $data_config = $this->dataConfigIndex($model);
        $globals = $this->globalNameSet($model);

        $out = array();
        foreach ($names as $name) {
            if (isset($form_fields[$name])) {
                $out[] = array('name' => $name, 'source' => 'form_field', 'detail' => 'Form field');
                continue;
            }
            if (isset($url_params[$name])) {
                $out[] = array('name' => $name, 'source' => 'url_param', 'detail' => 'URL parameter');
                continue;
            }
            $dc = $this->matchDataConfig($name, $data_config);
            if ($dc !== null) {
                $out[] = array('name' => $name, 'source' => 'data_config', 'detail' => $dc);
                continue;
            }
            if (isset($globals[$name])) {
                $out[] = array('name' => $name, 'source' => 'global', 'detail' => 'Global value');
                continue;
            }
            $out[] = array(
                'name' => $name,
                'source' => 'unmapped',
                'detail' => 'Not found in this section\'s configuration: sent as raw text unless a parent loop provides it.',
            );
        }
        return $out;
    }

    /**
     * @param string $template
     * @return string[] Unique names in first-use order
     */
    private function extractNames($template)
    {
        if ($template === '' || !preg_match_all('~\{\{\s*([^{}]+?)\s*\}\}~', $template, $m)) {
            return array();
        }
        $seen = array();
        $names = array();
        foreach ($m[1] as $raw) {
            $name = trim($raw);
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $names[] = $name;
        }
        return $names;
    }

    /**
     * @param object|null $model
     * @param string|null $style
     * @return array<string,true>
     */
    private function formFieldSet($model, $style)
    {
        $set = array();
        if (!is_object($model)) {
            return $set;
        }
        // Interview: declared child field names (LlmFormLogListModel)
        if (method_exists($model, 'getInterviewFieldNames')) {
            foreach ($model->getInterviewFieldNames() as $name) {
                $set[(string)$name] = true;
            }
        }
        // Feedback forms (llmFormRecord / llmFormLog): walk the form's input children.
        // extractContextFieldKeys() only lists placeholders in the template — not a source.
        if ($style === 'llmFormRecord' || $style === 'llmFormLog') {
            if (method_exists($model, 'get_children')) {
                $this->collectFormFieldNames($model->get_children(), $set);
            }
        }
        return $set;
    }

    /**
     * Same walk as LlmFormLogListModel::collectFieldNames: FormField children expose
     * get_name_base(); containers recurse. Duck-typed so unit tests need no FormFieldComponent.
     *
     * @param mixed $children
     * @param array<string,true> $set
     */
    private function collectFormFieldNames($children, array &$set)
    {
        if (!is_array($children) && !($children instanceof Traversable)) {
            return;
        }
        foreach ($children as $child) {
            if (!is_object($child) || !method_exists($child, 'get_style_instance')) {
                if (is_object($child) && method_exists($child, 'get_children')) {
                    $this->collectFormFieldNames($child->get_children(), $set);
                }
                continue;
            }
            $style = $child->get_style_instance();
            $is_form_field = false;
            if (is_object($style)) {
                if (class_exists('FormFieldComponent', false) && is_a($style, 'FormFieldComponent')) {
                    $is_form_field = true;
                } elseif (
                    method_exists($style, 'get_view')
                    && is_object($style->get_view())
                    && method_exists($style->get_view(), 'get_name_base')
                ) {
                    // No FormFieldComponent loaded (tests): treat get_name_base as a form field
                    $is_form_field = true;
                }
            }
            if ($is_form_field) {
                $view = $style->get_view();
                if (is_object($view) && method_exists($view, 'get_name_base')) {
                    $name = (string)$view->get_name_base();
                    if ($name !== '') {
                        $set[$name] = true;
                    }
                }
                continue;
            }
            if (method_exists($child, 'get_children')) {
                $this->collectFormFieldNames($child->get_children(), $set);
            }
        }
    }

    /**
     * Declared URL params appear in templates as {{__name__}} (StyleModel::accept_url_params).
     *
     * @param object|null $model
     * @return array<string,true>
     */
    private function urlParamPlaceholderSet($model)
    {
        $set = array();
        if (!is_object($model) || !method_exists($model, 'get_url_params')) {
            return $set;
        }
        $params = $model->get_url_params();
        if (!is_array($params)) {
            return $set;
        }
        foreach (array_keys($params) as $name) {
            $set['__' . $name . '__'] = true;
        }
        return $set;
    }

    /**
     * @param object|null $model
     * @return array{
     *   exact: array<string,string>,
     *   prefixes: string[],
     *   any: bool
     * }
     */
    private function dataConfigIndex($model)
    {
        $index = array('exact' => array(), 'prefixes' => array(), 'any' => false);
        if (!is_object($model) || !method_exists($model, 'get_db_field')) {
            return $index;
        }
        $raw = $model->get_db_field('data_config', '');
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return $index;
            }
            $decoded = json_decode($raw, true);
            $entries = is_array($decoded) ? $decoded : array();
        } elseif (is_array($raw)) {
            $entries = $raw;
        } else {
            return $index;
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $table = isset($entry['table']) ? (string)$entry['table'] : '';
            $detail = $table !== '' ? ('data_config: table ' . $table) : 'data_config';
            $scope = isset($entry['scope']) ? trim((string)$entry['scope']) : '';
            $prefix = $scope !== '' ? ($scope . '.') : '';

            if (!empty($entry['fields']) && is_array($entry['fields'])) {
                foreach ($entry['fields'] as $field) {
                    if (!is_array($field) || !isset($field['field_holder'])) {
                        continue;
                    }
                    $holder = (string)$field['field_holder'];
                    if ($holder === '') {
                        continue;
                    }
                    $index['exact'][$prefix . $holder] = $detail;
                }
            }

            $retrieve = isset($entry['retrieve']) ? (string)$entry['retrieve'] : '';
            if (strcasecmp($retrieve, 'JSON') === 0 && $table !== '') {
                // Display name needs a live dataTables lookup; the config only has `table`.
                // Authors usually write the table name (or the same string as the display name).
                $index['exact'][$prefix . $table] = $detail;
            }

            if (!empty($entry['all_fields'])) {
                if ($prefix !== '') {
                    $index['prefixes'][] = $prefix;
                } else {
                    $index['any'] = true;
                }
            }
        }
        return $index;
    }

    /**
     * @param string $name
     * @param array $index
     * @return string|null Detail when matched
     */
    private function matchDataConfig($name, array $index)
    {
        if (isset($index['exact'][$name])) {
            return $index['exact'][$name];
        }
        if (!empty($index['any'])) {
            return 'data_config';
        }
        foreach ($index['prefixes'] as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return 'data_config';
            }
        }
        return null;
    }

    /**
     * @param object|null $model
     * @return array<string,true>
     */
    private function globalNameSet($model)
    {
        $set = array();
        if (is_object($this->services) && method_exists($this->services, 'get_db')) {
            $db = $this->services->get_db();
            if (is_object($db) && method_exists($db, 'get_global_values')) {
                $values = $db->get_global_values();
                if (is_array($values)) {
                    foreach (array_keys($values) as $key) {
                        $set[(string)$key] = true;
                    }
                }
            }
        }
        // StyleModel::get_global_vars() is public
        if (is_object($model) && method_exists($model, 'get_global_vars')) {
            $vars = $model->get_global_vars();
            if (is_array($vars)) {
                foreach (array_keys($vars) as $key) {
                    $set[(string)$key] = true;
                }
            }
        }
        return $set;
    }
}
?>
