<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */
?>
<?php
require_once __DIR__ . "/../../../../../../component/style/formUserInput/FormUserInputModel.php";
require_once __DIR__ . "/../../../service/LlmLanguageUtility.php";
require_once __DIR__ . "/../../../service/LlmService.php";
require_once __DIR__ . "/../../../service/LlmCsrfService.php";
require_once __DIR__ . "/../../../service/LlmErrorReporter.php";

/**
 * Model for LLM form styles (llmFormRecord and llmFormLog).
 * Extends the core FormUserInputModel with LLM-specific configuration.
 */
class LlmFormModel extends FormUserInputModel
{
    private $llm_enabled;
    private $llm_model;
    private $llm_temperature;
    private $llm_max_tokens;
    private $llm_reasoning_effort;
    private $llm_context;
    private $llm_show_previous_result;
    private $llm_result_field_name;
    private $llm_result_meta_field_name;
    private $llm_result_placement;
    private $llm_result_panel;
    private $llm_result_title;
    private $llm_result_closable;
    private $llm_result_css;
    private $llm_result_css_mobile;
    private $llm_show_errors;
    private $llm_retry_enabled;
    private $llm_retry_label;
    private $llm_regenerate_enabled;
    private $llm_regenerate_label;
    private $llm_generating_text;
    private $use_small_buttons;
    private $llm_manual_feedback_enabled;
    private $llm_feedback_button_label;
    private $llm_feedback_button_color;

    /** @var array|null Module defaults for empty model/temperature/token/effort fields, read on first use. */
    private $module_defaults = null;

    /* Constructors ***********************************************************/

    /**
     * @param object $services
     * @param int $id
     * @param array $params
     * @param number $id_page
     * @param array $entry_record
     */
    public function __construct($services, $id, $params, $id_page, $entry_record)
    {
        parent::__construct($services, $id, $params, $id_page, $entry_record);

        $this->llm_enabled = $this->get_db_field('llm_enabled', '1');
        $this->llm_model = $this->get_db_field('llm_model', '');
        $this->llm_temperature = $this->get_db_field('llm_temperature', '1');
        $this->llm_max_tokens = $this->get_db_field('llm_max_tokens', '2048');
        $this->llm_reasoning_effort = $this->get_db_field('llm_reasoning_effort', 'default');
        $this->llm_context = $this->get_db_field('llm_context', '');
        $this->llm_show_previous_result = $this->get_db_field('llm_show_previous_result', '1');
        $this->llm_result_field_name = $this->get_db_field('llm_result_field_name', 'llm_result');
        $this->llm_result_meta_field_name = $this->get_db_field('llm_result_meta_field_name', 'llm_result_meta');
        $this->llm_result_placement = $this->get_db_field('llm_result_placement', 'bottom');
        $this->llm_result_panel = $this->get_db_field('llm_result_panel', 'card');
        $this->llm_result_title = $this->get_db_field('llm_result_title', 'Result');
        $this->llm_result_closable = $this->get_db_field('llm_result_closable', '1');
        $this->llm_result_css = $this->get_db_field('llm_result_css', '');
        $this->llm_result_css_mobile = $this->get_db_field('llm_result_css_mobile', '');
        $this->llm_show_errors = $this->get_db_field('llm_show_errors', '1');
        $this->llm_retry_enabled = $this->get_db_field('llm_retry_enabled', '1');
        $this->llm_retry_label = $this->get_db_field('llm_retry_label', 'Retry');
        $this->llm_regenerate_enabled = $this->get_db_field('llm_regenerate_enabled', '1');
        $this->llm_regenerate_label = $this->get_db_field('llm_regenerate_label', 'Regenerate');
        $this->llm_generating_text = $this->get_db_field('llm_generating_text', 'Generating response...');
        $this->use_small_buttons = $this->get_db_field('use_small_buttons', '1');
        $this->llm_manual_feedback_enabled = $this->get_db_field('llm_manual_feedback_enabled', '0');
        $this->llm_feedback_button_label = $this->get_db_field('llm_feedback_button_label', 'Generate Feedback');
        $this->llm_feedback_button_color = $this->get_db_field('llm_feedback_button_color', 'primary');
    }

    /* Public Getters *********************************************************/

    /** @return bool Whether LLM generation is enabled for this form. */
    public function isLlmEnabled()
    {
        return $this->llm_enabled === '1';
    }

    /**
     * Get the LLM model identifier. Falls back to LLM_DEFAULT_MODEL constant.
     *
     * @return string Scoped model identifier (e.g. "server/model-name").
     */
    public function getLlmModel()
    {
        if (!empty($this->llm_model)) {
            return $this->llm_model;
        }
        $defaults = $this->getModuleDefaults();
        if (!empty($defaults['model'])) {
            return $defaults['model'];
        }
        return defined('LLM_DEFAULT_MODEL') ? LLM_DEFAULT_MODEL : 'gpt-oss-120b';
    }

    /** @return float LLM temperature value (0.0–2.0). */
    public function getLlmTemperature()
    {
        if ($this->llm_temperature !== '' && $this->llm_temperature !== null) {
            return floatval($this->llm_temperature);
        }
        $defaults = $this->getModuleDefaults();
        if (isset($defaults['temperature']) && $defaults['temperature'] !== '') {
            return floatval($defaults['temperature']);
        }
        return floatval(defined('LLM_DEFAULT_TEMPERATURE') ? LLM_DEFAULT_TEMPERATURE : 1);
    }

    /** @return int Maximum token count for LLM response generation. */
    public function getLlmMaxTokens()
    {
        if ($this->llm_max_tokens !== '' && $this->llm_max_tokens !== null) {
            return intval($this->llm_max_tokens);
        }
        $defaults = $this->getModuleDefaults();
        if (isset($defaults['max_tokens']) && $defaults['max_tokens'] !== '') {
            return intval($defaults['max_tokens']);
        }
        return intval(defined('LLM_DEFAULT_MAX_TOKENS') ? LLM_DEFAULT_MAX_TOKENS : 2048);
    }

    /**
     * Reasoning / thinking effort (OpenAI / Anthropic). Empty = provider default.
     *
     * @return string
     */
    public function getLlmReasoningEffort()
    {
        if ($this->llm_reasoning_effort !== '' && $this->llm_reasoning_effort !== null) {
            return (string)$this->llm_reasoning_effort;
        }
        $defaults = $this->getModuleDefaults();
        if (isset($defaults['reasoning_effort']) && $defaults['reasoning_effort'] !== '') {
            return (string)$defaults['reasoning_effort'];
        }
        return defined('LLM_REASONING_EFFORT_DEFAULT') ? LLM_REASONING_EFFORT_DEFAULT : '';
    }

    /**
     * Module-wide model/temperature/token/effort defaults, read once per model.
     * An unreadable config yields no defaults, so callers fall back to the
     * LLM_DEFAULT_* constants.
     *
     * @return array
     */
    private function getModuleDefaults()
    {
        if ($this->module_defaults === null) {
            try {
                $llmService = new LlmService($this->services);
                $this->module_defaults = $llmService->getModuleDefaults();
            } catch (Exception $e) {
                $this->module_defaults = array();
            }
        }
        return $this->module_defaults;
    }

    /** @return string System prompt / context template with optional `{{field}}` placeholders. */
    public function getLlmContext()
    {
        return $this->llm_context;
    }

    // ===== Danger Detection (always on; empty section values use the global LLM settings) =====

    /** @return string Section danger keywords (comma-separated); empty uses the global LLM settings. */
    public function getDangerKeywords()
    {
        return $this->get_db_field('danger_keywords', '');
    }

    /** @return string[] Section alert recipients; empty uses the global LLM settings. */
    public function getDangerNotificationEmails()
    {
        $raw = (string)$this->get_db_field('danger_notification_emails', '');
        return array_values(array_filter(array_map('trim', preg_split('/[
;]+/', $raw))));
    }

    /** @return string Section markdown message shown when danger is detected; empty uses the global LLM settings. */
    public function getDangerBlockedMessage()
    {
        return $this->get_db_field('danger_blocked_message', '');
    }

    /** @return bool Whether the previous LLM result is shown before regeneration. */
    public function isShowPreviousResult()
    {
        return $this->llm_show_previous_result === '1';
    }

    /** @return string DataTable column name where the LLM result text is stored. */
    public function getLlmResultFieldName()
    {
        return $this->llm_result_field_name;
    }

    /** @return string DataTable column name where the LLM result metadata JSON is stored. */
    public function getLlmResultMetaFieldName()
    {
        return $this->llm_result_meta_field_name;
    }

    /** @return string Result panel placement relative to the form ('top'|'bottom'|'left'|'right'). */
    public function getLlmResultPlacement()
    {
        return $this->llm_result_placement;
    }

    /** @return string Result panel display mode ('default'|'card'|'modal'|'collapse'). */
    public function getLlmResultPanel()
    {
        return $this->llm_result_panel;
    }

    /** @return string Title text displayed at the top of the result panel. */
    public function getLlmResultTitle()
    {
        return $this->llm_result_title;
    }

    /** @return bool Whether the user can close/dismiss the result panel. */
    public function isLlmResultClosable()
    {
        return $this->llm_result_closable === '1';
    }

    /** @return string CSS class(es) applied to the result panel container. */
    public function getLlmResultCss()
    {
        return $this->llm_result_css;
    }

    /** @return string Mobile-specific CSS class(es) for the result panel. */
    public function getLlmResultCssMobile()
    {
        return $this->llm_result_css_mobile;
    }

    /** @return bool Whether LLM error messages are shown to the user. */
    public function isShowErrors()
    {
        return $this->llm_show_errors === '1';
    }

    /** @return bool Whether the retry button is available after an LLM error. */
    public function isRetryEnabled()
    {
        return $this->llm_retry_enabled === '1';
    }

    /** @return string Label text for the retry button. */
    public function getRetryLabel()
    {
        return $this->llm_retry_label;
    }

    /** @return bool Whether the regenerate button is shown after successful results. */
    public function isRegenerateEnabled()
    {
        return $this->llm_regenerate_enabled === '1';
    }

    /** @return string Label text for the regenerate button. */
    public function getRegenerateLabel()
    {
        return $this->llm_regenerate_label;
    }

    /** @return string Text shown while the LLM is generating a response (loading indicator). */
    public function getGeneratingText()
    {
        return $this->llm_generating_text;
    }

    /** @return bool Whether to render compact (small) action buttons. */
    public function isUseSmallButtons()
    {
        return $this->use_small_buttons === '1';
    }

    /** @return bool Whether the manual feedback mode is available (skip LLM, enter feedback directly). */
    public function isManualFeedbackEnabled()
    {
        return $this->llm_manual_feedback_enabled === '1';
    }

    /** @return string Label text for the manual feedback button. */
    public function getFeedbackButtonLabel()
    {
        return $this->llm_feedback_button_label;
    }

    /** @return string Bootstrap color class for the feedback button (e.g. 'primary', 'secondary'). */
    public function getFeedbackButtonColor()
    {
        return $this->llm_feedback_button_color;
    }

    /**
     * Extract field names referenced in the llm_context template.
     * Looks for {{field_name}} patterns in the raw context text.
     *
     * @return array List of field name strings
     */
    public function extractContextFieldKeys()
    {
        $context = strip_tags($this->llm_context);
        if (empty($context)) return [];
        if (!preg_match_all('/\{\{(\w+)\}\}/', $context, $matches)) {
            return [];
        }
        return array_values(array_unique($matches[1]));
    }

    /**
     * Get the previous LLM result from the stored record data.
     * Falls back to a direct `dataTables` lookup when the entry record
     * cached on the model does not yet include the LLM result column
     * (the parent's `reload_children()` runs before the LLM save in the
     * same request, so a freshly-saved result is only visible on the
     * next page load).
     *
     * @return string|null The previous LLM result or null
     */
    public function getPreviousLlmResult()
    {
        if (!$this->isShowPreviousResult()) {
            return null;
        }
        $field_name = $this->getLlmResultFieldName();
        $entry_data = $this->get_entry_record_data();
        if (is_array($entry_data) && array_key_exists($field_name, $entry_data) && $entry_data[$field_name] !== null && $entry_data[$field_name] !== '') {
            return $entry_data[$field_name];
        }
        $record = $this->loadLatestUserRecord();
        if (is_array($record) && array_key_exists($field_name, $record) && $record[$field_name] !== null && $record[$field_name] !== '') {
            return $record[$field_name];
        }
        return null;
    }

    /**
     * Get the previous LLM result metadata. Falls back to a direct
     * `dataTables` lookup for the same reason as `getPreviousLlmResult()`.
     *
     * @return array|null Parsed metadata or null
     */
    public function getPreviousLlmMeta()
    {
        if (!$this->isShowPreviousResult()) {
            return null;
        }
        $field_name = $this->getLlmResultMetaFieldName();
        $entry_data = $this->get_entry_record_data();
        if (is_array($entry_data) && isset($entry_data[$field_name])) {
            $meta = json_decode($entry_data[$field_name], true);
            if (is_array($meta)) {
                return $meta;
            }
        }
        $record = $this->loadLatestUserRecord();
        if (is_array($record) && isset($record[$field_name])) {
            $meta = json_decode($record[$field_name], true);
            return is_array($meta) ? $meta : null;
        }
        return null;
    }

    /**
     * Return the current record id for the logged-in user, or null if no
     * record exists yet. Used by the frontend to seed regenerate / retry
     * actions on first load.
     *
     * @return int|string|null
     */
    public function getCurrentRecordId()
    {
        $entry_data = $this->get_entry_record_data();
        if (is_array($entry_data)) {
            if (isset($entry_data[ENTRY_RECORD_ID]) && $entry_data[ENTRY_RECORD_ID]) {
                return $entry_data[ENTRY_RECORD_ID];
            }
            if (isset($entry_data['record_id']) && $entry_data['record_id']) {
                return $entry_data['record_id'];
            }
        }
        $record = $this->loadLatestUserRecord();
        if (is_array($record)) {
            return $record[ENTRY_RECORD_ID] ?? $record['record_id'] ?? null;
        }
        return null;
    }

    /**
     * Directly load the latest data record for the current user from the
     * form's `dataTables` storage. Bypasses the model's cached
     * `entry_record`, which may not yet reflect writes made later in the
     * same request.
     *
     * @return array|null
     */
    private function loadLatestUserRecord()
    {
        $user_id = $_SESSION['id_user'] ?? null;
        if (!$user_id) {
            return null;
        }
        $services = $this->get_services();
        if (!$services) {
            return null;
        }
        $user_input = $services->get_user_input();
        if (!$user_input) {
            return null;
        }
        $table_name = sprintf('%010d', $this->section_id);
        $form_id = $user_input->get_dataTable_id($table_name);
        if (!$form_id) {
            return null;
        }
        $data = $user_input->get_data($form_id, 'ORDER BY record_id DESC', true, $user_id, true);
        return is_array($data) && !empty($data) ? $data : null;
    }

    /**
     * Get the user's selected language code.
     *
     * @return string Language code (e.g. 'en', 'de')
     */
    public function getUserLanguage()
    {
        return LlmLanguageUtility::getUserLanguageCode('en');
    }

    /**
     * Whether the prompt gets the "answer in the participant's UI language"
     * rule (`llm_use_user_language`, on by default to match pre-1.6.0
     * behaviour; uncheck so the author context alone decides).
     *
     * @return bool
     */
    public function useUserLanguage()
    {
        return $this->get_db_field('llm_use_user_language', '1') === '1';
    }

    /**
     * Get all LLM-specific configuration as an array for the React frontend.
     *
     * @return array
     */
    public function getLlmConfig()
    {
        return [
            'llmEnabled' => $this->isLlmEnabled(),
            'llmModel' => $this->getLlmModel(),
            'llmTemperature' => $this->getLlmTemperature(),
            'llmMaxTokens' => $this->getLlmMaxTokens(),
            'llmResultPlacement' => $this->getLlmResultPlacement(),
            'llmResultPanel' => $this->getLlmResultPanel(),
            'llmResultTitle' => $this->getLlmResultTitle(),
            'llmResultClosable' => $this->isLlmResultClosable(),
            'llmResultCss' => $this->getLlmResultCss(),
            'llmResultCssMobile' => $this->getLlmResultCssMobile(),
            'llmShowErrors' => $this->isShowErrors(),
            // Global LLM unavailable message, participant language (v1.12.0)
            'llmErrorMessage' => LlmErrorReporter::userMessage($this->db),
            'llmRetryEnabled' => $this->isRetryEnabled(),
            'llmRetryLabel' => $this->getRetryLabel(),
            'llmRegenerateEnabled' => $this->isRegenerateEnabled(),
            'llmRegenerateLabel' => $this->getRegenerateLabel(),
            'llmGeneratingText' => $this->getGeneratingText(),
            'useSmallButtons' => $this->isUseSmallButtons(),
            'manualFeedbackEnabled' => $this->isManualFeedbackEnabled(),
            'feedbackButtonLabel' => $this->getFeedbackButtonLabel(),
            'feedbackButtonColor' => $this->getFeedbackButtonColor(),
            'contextFieldKeys' => $this->extractContextFieldKeys(),
            'debug' => defined('DEBUG') && DEBUG,
            'llmShowPreviousResult' => $this->isShowPreviousResult(),
            'llmResultFieldName' => $this->getLlmResultFieldName(),
            'previousResult' => $this->getPreviousLlmResult(),
            'previousMeta' => $this->getPreviousLlmMeta(),
            'userLanguage' => $this->getUserLanguage(),
            'sectionId' => $this->section_id,
            'currentRecordId' => $this->getCurrentRecordId(),
            'csrfToken' => LlmCsrfService::getToken(),
        ];
    }

    /**
     * Ensure the dataTable exists for this form section.
     * Creates it with a displayName derived from the form name field.
     * Also syncs the displayName if the form name has changed.
     */
    private function ensureDataTable()
    {
        $table_name = sprintf('%010d', $this->section_id);
        $form_name = $this->get_db_field('name', '');
        $user_input = $this->get_services()->get_user_input();
        $db = $this->get_services()->get_db();

        $table_id = $user_input->get_dataTable_id($table_name);

        if (!$table_id) {
            $display = !empty($form_name) ? $form_name : ('llmForm_' . $this->section_id);
            $table_id = $db->insert('dataTables', [
                'name' => $table_name,
                'displayName' => $display,
            ]);
        } else if (!empty($form_name)) {
            $current_display = $user_input->get_dataTable_displayName($table_id);
            if ($current_display !== $form_name) {
                $db->execute_update_db(
                    "UPDATE dataTables SET displayName = :displayName WHERE id = :id",
                    [':displayName' => $form_name, ':id' => $table_id]
                );
            }
        }
    }

    /**
     * Extract a field content value from CMS post-update field payload.
     *
     * Expected shape:
     *  $field[language_id][gender_id]['content']
     *
     * @param mixed $field_payload
     * @return string|null
     */
    private function getCmsFieldContent($field_payload)
    {
        if (!is_array($field_payload)) {
            return null;
        }
        foreach ($field_payload as $lang_entries) {
            if (!is_array($lang_entries)) {
                continue;
            }
            foreach ($lang_entries as $gender_entry) {
                if (is_array($gender_entry) && array_key_exists('content', $gender_entry)) {
                    return $gender_entry['content'];
                }
            }
        }
        return null;
    }

    /**
     * Get the entry record data for the current user (record mode).
     *
     * @return array|null
     */
    private function get_entry_record_data()
    {
        if (isset($this->entry_record) && is_array($this->entry_record)) {
            return $this->entry_record;
        }
        return null;
    }

    /**
     * Get the section ID
     *
     * @return int Section ID
     */
    public function get_section_id()
    {
        return $this->section_id;
    }

    /**
     * Called after a section using this style is created in CMS.
     * Ensure the backing data table exists immediately.
     */
    public function cms_post_create_callback($model, $section_name, $section_style_id, $relation, $id)
    {
        $this->ensureDataTable();
    }

    /**
     * Called after style fields are updated in CMS.
     * Keep dataTables.displayName in sync with the "name" field.
     */
    public function cms_post_update_callback($model, $data)
    {
        if (!isset($data['name'])) {
            return;
        }
        $display_name = $this->getCmsFieldContent($data['name']);
        if ($display_name === null) {
            return;
        }
        $this->set_dataTables_displayName($this->section_id, $display_name);
    }
}
?>
