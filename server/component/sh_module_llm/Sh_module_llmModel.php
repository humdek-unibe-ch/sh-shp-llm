<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */
?>
<?php
require_once __DIR__ . "/../../../../../component/BaseModel.php";
require_once __DIR__ . "/../../service/LlmService.php";
require_once __DIR__ . "/../../service/LlmModelCapabilities.php";
require_once __DIR__ . "/../../service/LlmApiKeysConfigService.php";
require_once __DIR__ . "/../../service/LlmSettingsValidator.php";

/**
 * Model for the LLM Settings module.
 * Reads configuration from the sh_module_llm page fields and exposes
 * them as structured data for the React settings UI.
 */
class Sh_module_llmModel extends BaseModel
{
    /** @var int Canonical language ID used for global plugin config storage */
    private const CONFIG_LANGUAGE_ID = 1;

    /** @var int|null The page ID of sh_module_llm */
    private $configPageId;

    /** @var array|null Cached page fields */
    private $pageFields;

    public function __construct($services)
    {
        parent::__construct($services);
        $this->configPageId = $this->db->fetch_page_id_by_keyword(PAGE_LLM_CONFIG);
    }

    /**
     * @return int|null Page ID of the sh_module_llm page
     */
    public function getConfigPageId()
    {
        return $this->configPageId;
    }

    /**
     * Load all page fields for the config page via stored procedure.
     * @return array Associative array of field_name => value
     */
    public function getPageFields()
    {
        if ($this->pageFields !== null) {
            return $this->pageFields;
        }

        $result = $this->db->query_db_first(
            "CALL get_page_fields(:id_page, :id_languages, :id_default_languages, '', '')",
            [
                'id_page' => $this->configPageId,
                'id_languages' => self::CONFIG_LANGUAGE_ID,
                'id_default_languages' => self::CONFIG_LANGUAGE_ID,
            ]
        );

        $this->pageFields = $result ?: [];
        return $this->pageFields;
    }

    /**
     * Get all settings organized by group with metadata for the React form.
     * @return array
     */
    public function getStructuredSettings()
    {
        $fields = $this->getPageFields();

        // The browser never receives a stored key: only has_key / last four
        // characters / source per server (see LlmApiKeysConfigService).
        $apiKeysField = $this->buildField('llm_api_keys', $fields, 'json', 'API Keys',
            'Configure one or more LLM API servers. Each server needs a name, an https base URL and an API key. Stored keys are never shown again: leave the key empty to keep the current one.');
        $apiKeysField['value'] = LlmApiKeysConfigService::toClientJson($fields['llm_api_keys'] ?? '');
        $apiKeysField['meta'] = $this->getSecretsStatus();

        return [
            'api' => [
                'label' => 'API Configuration',
                'fields' => [
                    $apiKeysField,
                ],
            ],
            'model_defaults' => [
                'label' => 'Model Defaults',
                'fields' => [
                    $this->buildField('llm_default_model', $fields, 'select-llm-model', 'Default Model',
                        'Default LLM model used when a component does not specify one.'),
                    $this->buildField('llm_temperature', $fields, 'text', 'Temperature',
                        'Controls randomness (0-2). Lower values produce more deterministic output.'),
                    $this->buildField('llm_max_tokens', $fields, 'number', 'Max Tokens',
                        'Maximum number of tokens to generate per response.'),
                    $this->buildField('llm_reasoning_effort', $fields, 'select', 'Reasoning Effort',
                        'Thinking depth for OpenAI / Anthropic reasoning models. Default leaves the provider default (usually medium/high). GPUStack ignores this until models support it.',
                        LlmModelCapabilities::getReasoningEffortModuleOptions($this->db)),
                    $this->buildField('llm_timeout', $fields, 'number', 'Timeout (seconds)',
                        'Request timeout in seconds for LLM API calls.'),
                ],
            ],
            'safety' => [
                'label' => 'Safety',
                'fields' => [
                    $this->buildField('danger_keywords', $fields, 'textarea', 'Danger Keywords',
                        'Comma-separated keywords and phrases. Danger detection is always on for every LLM section: participant messages are scanned before the LLM is called, and the keywords are added to the LLM safety instructions. A section can replace this list in its own field.'),
                    $this->buildField('danger_notification_emails', $fields, 'textarea', 'Notification Emails',
                        'One address per line or separated by semicolons. They receive an alert email (sent through the job scheduler) when danger is detected. A section can replace this list in its own field.'),
                    $this->buildTranslatedField('danger_blocked_message', 'markdown', 'Blocked Message',
                        'Markdown message shown to the participant when danger is detected, per language. A section can replace it in its own field.'),
                ],
            ],
            'messages' => [
                'label' => 'Participant Messages',
                'fields' => [
                    $this->buildTranslatedField('llm_error_message', 'text', 'LLM Unavailable Message',
                        'Shown to participants, per language, when the LLM cannot answer (timeout, connection or provider error, no valid answer) in every LLM chat, interview, feedback and agentic chat. Technical details stay in the server log. Empty = built-in default.'),
                ],
            ],
            'audit' => [
                'label' => 'Request Audit',
                'fields' => [
                    $this->buildField('llm_trace_store_blobs', $fields + ['llm_trace_store_blobs' => LLM_TRACE_STORE_BLOBS_DEFAULT], 'checkbox', 'Store full request payloads',
                        'Every LLM call is stored as a verified request trace. While this is on, the full context and request payload are stored too (dual write) so traces can be compared with them (llm_verify_traces.php reports blob_mismatch). Off (default): payloads are stored only for a request whose trace could not be verified.'),
                ],
            ],
            'memory' => [
                'label' => 'Memory Configuration',
                'fields' => [
                    $this->buildField('llm_memory_enabled', $fields, 'checkbox', 'Enable Memory System',
                        'Enable the global user memory system for personalized AI responses.'),
                    $this->buildField('llm_memory_storage_mode', $fields, 'select', 'Storage Mode',
                        'How memory updates are persisted.',
                        $this->getStorageModeOptions()),
                ],
            ],
        ];
    }

    /**
     * Encryption status of the stored API keys for the settings UI (no keys).
     *
     * @return array{encryption_available:bool,plain_keys:int,master_key_name:string}
     */
    public function getSecretsStatus()
    {
        $fields = $this->getPageFields();
        return [
            'encryption_available' => LlmSecretService::isEncryptionAvailable(),
            'plain_keys' => LlmApiKeysConfigService::countPlainKeys($fields['llm_api_keys'] ?? ''),
            'master_key_name' => LlmSecretService::MASTER_KEY_NAME,
        ];
    }

    /**
     * Validate posted settings. Nothing is stored here: the caller stores
     * `values` only when `errors` is empty.
     *
     * @param array $posted setting name => raw value (names already whitelisted)
     * @return array{values:array<string,string>,errors:array<string,string[]>}
     */
    public function validateSettings(array $posted)
    {
        $context = [
            'reasoning_codes' => LlmModelCapabilities::getReasoningEffortCodes($this->db),
            'storage_modes' => array_column($this->getStorageModeOptions(), 'value'),
        ];

        $values = [];
        $errors = [];
        foreach ($posted as $name => $raw) {
            if ($name === 'llm_api_keys') {
                $messages = [];
                $json = LlmApiKeysConfigService::prepareForSave(
                    is_string($raw) ? $raw : '',
                    $this->getPageFields()['llm_api_keys'] ?? '',
                    $messages
                );
                if ($json === null) {
                    $errors[$name] = $messages;
                } else {
                    $values[$name] = $json;
                }
                continue;
            }

            if ($name === 'danger_blocked_message' || $name === 'llm_error_message') {
                $known = array_column($this->getLanguages(), 'id');
                if (!is_array($raw)) {
                    $errors[$name] = ['Send one text per language.'];
                    continue;
                }
                $texts = [];
                foreach ($raw as $languageId => $text) {
                    if (!in_array((int)$languageId, $known, true) || ($text !== null && !is_scalar($text))) {
                        $errors[$name] = ['Unknown language or invalid text.'];
                        continue 2;
                    }
                    $texts[(int)$languageId] = trim((string)$text);
                }
                $values[$name] = $texts;
                continue;
            }

            $result = LlmSettingsValidator::validate($name, $raw, $context);
            if ($result['error'] !== null) {
                $errors[$name] = [$result['error']];
            } else {
                $values[$name] = $result['value'];
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Encrypt the API keys that are still stored as plain text.
     * The caller checks LlmSecretService::isEncryptionAvailable() first.
     *
     * @return int Number of keys that were encrypted
     */
    public function protectStoredApiKeys()
    {
        $converted = 0;
        $json = LlmApiKeysConfigService::protectStoredKeys($this->getPageFields()['llm_api_keys'] ?? '', $converted);
        if ($converted > 0) {
            $this->saveSetting('llm_api_keys', $json);
        }
        return $converted;
    }

    /**
     * Build a structured field descriptor for the settings UI.
     *
     * @param string      $name    Field name key.
     * @param array       $fields  All page field values.
     * @param string      $type    Field type (text, number, select, etc.).
     * @param string      $label   Human-readable label.
     * @param string      $help    Help text description.
     * @param array|null  $options Select options for dropdown fields.
     * @return array Structured field array for the React settings form.
     */
    private function buildField($name, $fields, $type, $label, $help, $options = null)
    {
        $field = [
            'name' => $name,
            'type' => $type,
            'label' => $label,
            'help' => $help,
            'value' => $fields[$name] ?? '',
        ];
        if ($options !== null) {
            $field['options'] = $options;
        }
        return $field;
    }

    /**
     * Build a per-language field for the React settings form: `value` maps
     * id_languages => content, `languages` lists the system languages.
     *
     * @return array Structured field array for the React settings form.
     */
    private function buildTranslatedField($name, $type, $label, $help)
    {
        $field = $this->buildField($name, [], $type, $label, $help);
        $field['translatable'] = true;
        $field['value'] = $this->getTranslations($name);
        $field['languages'] = $this->getLanguages();
        return $field;
    }

    /** @return array<int,string> id_languages => content of a per-language config field */
    private function getTranslations($fieldName)
    {
        $fid = $this->resolveFieldId($fieldName);
        if (!$fid) {
            return [];
        }
        $rows = $this->db->query_db(
            "SELECT id_languages, content FROM pages_fields_translation WHERE id_pages = ? AND id_fields = ?",
            [$this->configPageId, $fid]
        );
        $values = [];
        foreach ($rows ?: [] as $row) {
            if ((int)$row['id_languages'] !== self::CONFIG_LANGUAGE_ID) {
                $values[(int)$row['id_languages']] = (string)$row['content'];
            }
        }
        return $values;
    }

    /** @return array<int,array{id:int,locale:string,language:string}> The system languages */
    private function getLanguages()
    {
        $languages = [];
        foreach ($this->db->fetch_languages() ?: [] as $language) {
            $languages[] = [
                'id' => (int)$language['id'],
                'locale' => (string)$language['locale'],
                'language' => (string)$language['language'],
            ];
        }
        return $languages;
    }

    /** @return array Select options for the memory storage mode dropdown, loaded from lookups. */
    private function getStorageModeOptions()
    {
        try {
            $lookups = $this->db->query_db(
                "SELECT lookup_code, lookup_value, lookup_description FROM lookups WHERE type_code = ? ORDER BY lookup_value",
                ['llmMemoryStorageMode']
            );
            $options = [];
            foreach ($lookups as $row) {
                $options[] = [
                    'value' => $row['lookup_code'],
                    'label' => $row['lookup_value'] . ' - ' . $row['lookup_description'],
                ];
            }
            return $options;
        } catch (Exception $e) {
            return [
                ['value' => 'memory_storage_both', 'label' => 'both'],
                ['value' => 'memory_storage_record', 'label' => 'record'],
                ['value' => 'memory_storage_log', 'label' => 'log'],
            ];
        }
    }

    /**
     * Save a single setting value back to pages_fields_translation.
     *
     * @param string $fieldName
     * @param string $value
     * @param int $languageId Language row (1 = language independent; per-language fields use the system languages)
     * @return bool
     */
    public function saveSetting($fieldName, $value, $languageId = self::CONFIG_LANGUAGE_ID)
    {
        $fid = $this->resolveFieldId($fieldName);
        if (!$fid) {
            return false;
        }

        // Ensure the config page is wired to this field (needed for get_page_fields)
        $this->ensurePageFieldLink($fid, $fieldName);

        $existing = $this->db->query_db_first(
            "SELECT id_pages FROM pages_fields_translation WHERE id_pages = ? AND id_fields = ? AND id_languages = ?",
            [$this->configPageId, $fid, $languageId]
        );

        if ($existing) {
            $this->db->execute_update_db(
                "UPDATE pages_fields_translation SET content = ? WHERE id_pages = ? AND id_fields = ? AND id_languages = ?",
                [$value, $this->configPageId, $fid, $languageId]
            );
        } else {
            $this->db->execute_update_db(
                "INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) VALUES (?, ?, ?, ?)",
                [$this->configPageId, $fid, $languageId, $value]
            );
        }

        $this->pageFields = null;

        if ($fieldName === 'llm_api_keys') {
            try {
                $llmService = new LlmService($this->services);
                $llmService->clearAvailableModelsCache();
            } catch (Exception $e) {
                // Non-fatal: next models fetch will refresh within TTL
            }
        }

        return true;
    }

    /**
     * Push module model/temperature/max_tokens into styles_fields.default_value
     * for LLM styles so new CMS sections are prefilled from current settings.
     * Existing section content is left untouched.
     *
     * @return void
     */
    public function syncStyleFieldDefaultsFromModuleSettings()
    {
        $fields = $this->getPageFields();
        $map = [
            'llm_model' => trim((string)($fields['llm_default_model'] ?? '')),
            'llm_temperature' => trim((string)($fields['llm_temperature'] ?? '')),
            'llm_max_tokens' => trim((string)($fields['llm_max_tokens'] ?? '')),
            'llm_reasoning_effort' => trim((string)($fields['llm_reasoning_effort'] ?? '')),
        ];

        $styles = ['llmChat', 'llmFormRecord', 'llmFormLog'];
        foreach ($styles as $styleName) {
            foreach ($map as $fieldName => $value) {
                if ($value === '') {
                    continue;
                }
                $this->db->execute_update_db(
                    "UPDATE styles_fields sf
                     INNER JOIN styles s ON s.id = sf.id_styles
                     INNER JOIN fields f ON f.id = sf.id_fields
                     SET sf.default_value = ?
                     WHERE s.name = ? AND f.name = ?",
                    [$value, $styleName, $fieldName]
                );
            }
        }
    }

    /**
     * Resolve a fields.id by name, self-healing llm_default_model when missing
     * (legacy installs where the v1.0.0 field insert failed).
     *
     * @param string $fieldName
     * @return int|null
     */
    private function resolveFieldId($fieldName)
    {
        $fieldId = $this->db->query_db_first(
            "SELECT id FROM fields WHERE name = ?",
            [$fieldName]
        );
        if ($fieldId) {
            return (int)$fieldId['id'];
        }

        if ($fieldName !== 'llm_default_model') {
            return null;
        }

        return $this->ensureDefaultModelFieldExists();
    }

    /**
     * Create select-llm-model field type + llm_default_model field if absent.
     *
     * @return int|null New or existing field id
     */
    private function ensureDefaultModelFieldExists()
    {
        $type = $this->db->query_db_first(
            "SELECT id FROM fieldType WHERE name = ?",
            ['select-llm-model']
        );
        if (!$type) {
            $this->db->execute_update_db(
                "INSERT INTO fieldType (name, position) VALUES (?, ?)",
                ['select-llm-model', 7]
            );
            $type = $this->db->query_db_first(
                "SELECT id FROM fieldType WHERE name = ?",
                ['select-llm-model']
            );
        }
        if (!$type) {
            return null;
        }

        $this->db->execute_update_db(
            "INSERT IGNORE INTO fields (name, id_type, display) VALUES (?, ?, ?)",
            ['llm_default_model', $type['id'], 0]
        );

        $field = $this->db->query_db_first(
            "SELECT id FROM fields WHERE name = ?",
            ['llm_default_model']
        );
        return $field ? (int)$field['id'] : null;
    }

    /**
     * Ensure pages_fields (and pageType_fields) link exists for a config field.
     *
     * @param int $fieldId
     * @param string $fieldName
     * @return void
     */
    private function ensurePageFieldLink($fieldId, $fieldName)
    {
        if (!$this->configPageId || !$fieldId) {
            return;
        }

        $defaults = [
            'llm_default_model' => 'gpt-oss-120b',
            'llm_temperature' => '1',
            'llm_max_tokens' => '2048',
            'llm_timeout' => '30',
            'llm_trace_store_blobs' => LLM_TRACE_STORE_BLOBS_DEFAULT,
        ];
        $defaultValue = $defaults[$fieldName] ?? '';
        $help = $fieldName === 'llm_default_model'
            ? 'Default LLM model to use'
            : '';

        $existing = $this->db->query_db_first(
            "SELECT id_pages FROM pages_fields WHERE id_pages = ? AND id_fields = ?",
            [$this->configPageId, $fieldId]
        );
        if (!$existing) {
            $this->db->execute_update_db(
                "INSERT INTO pages_fields (id_pages, id_fields, default_value, help) VALUES (?, ?, ?, ?)",
                [$this->configPageId, $fieldId, $defaultValue, $help]
            );
        }

        $pageType = $this->db->query_db_first(
            "SELECT id FROM pageType WHERE name = ?",
            ['sh_module_llm']
        );
        if ($pageType) {
            $ptExisting = $this->db->query_db_first(
                "SELECT id_pageType FROM pageType_fields WHERE id_pageType = ? AND id_fields = ?",
                [$pageType['id'], $fieldId]
            );
            if (!$ptExisting) {
                $this->db->execute_update_db(
                    "INSERT INTO pageType_fields (id_pageType, id_fields, default_value, help) VALUES (?, ?, ?, ?)",
                    [$pageType['id'], $fieldId, $defaultValue, $help]
                );
            }
        }
    }
}
