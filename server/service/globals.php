<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * LLM Plugin Global Constants and Configuration
 *
 * This file is auto-loaded during SelfHelp plugin initialization via
 * Selfhelp::loadPluginGlobals(). It defines all plugin-wide constants
 * covering page routing, rate limiting, API configuration, file handling,
 * model capabilities, memory subsystem, and evaluation types.
 *
 * The static class LlmModelCapabilities (model and file-type helpers) is
 * loaded at the bottom of this file.
 *
 * @package LLM Plugin
 * @see LlmModelCapabilities For model-related utility methods
 */

/* =========================================================================
 * ADMIN PAGE ROUTING
 * ========================================================================= */

define('LLM_ADMIN_PAGE_KEYWORD', 'moduleLlmAdminConsole');

/* =========================================================================
 * FILE UPLOAD DIRECTORY
 * ========================================================================= */

define('LLM_UPLOAD_FOLDER', 'upload');

/* =========================================================================
 * RATE LIMITING
 * Per-user request throttling to protect backend LLM infrastructure.
 * ========================================================================= */

define('LLM_RATE_LIMIT_REQUESTS_PER_MINUTE', 10);
define('LLM_RATE_LIMIT_CONCURRENT_CONVERSATIONS', 3);
define('LLM_RATE_LIMIT_COOLDOWN_SECONDS', 60);

// Guests (GUEST_USER_ID) are throttled per browser session; this is the
// site-wide ceiling for all guest sessions together, per minute.
define('LLM_RATE_LIMIT_GUEST_GLOBAL_REQUESTS_PER_MINUTE', 60);

// Speech-to-text calls a paid model on up to 25 MB per upload. It has a
// per-user budget of its own, so recordings cannot use up the chat budget
// above (and the other way round).
define('LLM_RATE_LIMIT_SPEECH_REQUESTS_PER_MINUTE', 6);

/* =========================================================================
 * DEFAULT LLM PARAMETERS
 * Applied when CMS fields are empty or not configured.
 * ========================================================================= */

define('LLM_DEFAULT_MODEL', 'gpt-oss-120b');
define('LLM_DEFAULT_TEMPERATURE', 1);
define('LLM_DEFAULT_MAX_TOKENS', 2048);
define('LLM_DEFAULT_TIMEOUT', 30);
// Attempts per LLM request when the reply fails schema validation or the
// provider hits a transient error (1 = never retry).
define('LLM_RESPONSE_MAX_ATTEMPTS', 3);
define('LLM_MODELS_FETCH_TIMEOUT', 5);
define('LLM_DEFAULT_CONVERSATION_LIMIT', 20);
define('LLM_DEFAULT_MESSAGE_LIMIT', 100);

// Danger detection fallbacks, used only when neither the section nor the global
// LLM settings (Safety) provide a value. The migration seeds the same values.
define('LLM_DEFAULT_DANGER_KEYWORDS', 'suicide,selbstmord,kill myself,mich umbringen,self-harm,selbstverletzung,harm myself,mir schaden,end my life,mein leben beenden,overdose,überdosis,kill someone,jemanden töten,harm others,anderen schaden');
define('LLM_DEFAULT_DANGER_BLOCKED_MESSAGE', "I noticed some concerning content in your message. While I want to help, I'm not equipped to handle sensitive topics like this.\n\n"
    . "**Please consider reaching out to:**\n"
    . "- A trusted friend or family member\n"
    . "- A mental health professional\n"
    . "- Crisis hotlines in your area\n\n"
    . "If you're in immediate danger, please contact emergency services.\n\n"
    . "*Your well-being is important. Take care of yourself.*");

// Request traces (see doc/request-traces.md): every LLM call stores a verified trace.
// sent_context / request_payload are stored only for a request whose trace could not
// be verified, unless llm_trace_store_blobs is switched on (dual write).
define('LLM_TRACE_FORMAT_VERSION', 1);
define('LLM_TRACE_STORE_BLOBS_DEFAULT', '0');
define('LLM_PROMPT_OWNER_SYSTEM', 'system');
// Global Values at least this long are stored once for all users in a trace
// (shared chunk) instead of inside the per-user text of every request.
define('LLM_TRACE_SHARED_GLOBAL_VALUE_MIN_LENGTH', 200);

/**
 * Reasoning / thinking effort (OpenAI, Anthropic, future GPUStack).
 * Options live in `lookups` (type_code = LLM_LOOKUP_TYPE_REASONING_EFFORT).
 * `default` means omit the API parameter (provider default).
 */
define('LLM_LOOKUP_TYPE_REASONING_EFFORT', 'llmReasoningEffort');
define('LLM_REASONING_EFFORT_DEFAULT', 'default');

/* =========================================================================
 * PHP CLI BINARY
 * Used by async/background workers spawned by the LLM plugin.
 * ========================================================================= */

define('LLM_PHP_CLI_BINARY', 'D:\\DevTools\\wamp64\\bin\\php\\php8.3.14\\php.exe');

/* =========================================================================
 * API ENDPOINTS (OpenAI-compatible paths)
 * ========================================================================= */

define('LLM_API_CHAT_COMPLETIONS', '/chat/completions');
define('LLM_API_MODELS', '/models');

/* =========================================================================
 * TRANSACTION LOGGING
 * Values stored in the `transactions` table's `transaction_by` column
 * to identify which subsystem originated the change.
 * ========================================================================= */

define('TRANSACTION_BY_LLM_PLUGIN', 'by_llm_plugin');
define('TRANSACTION_BY_LLM_SCRIPT', 'by_llm_script');

/* =========================================================================
 * LLM SCRIPTS & PROMPT LAB
 * ========================================================================= */

define('ACTION_JOB_TYPE_LLM_SCRIPT', 'llm_script');
define('LLM_TABLE_SCRIPTS', 'llm_scripts');
define('LLM_SCRIPTS_PAGE_KEYWORD', 'moduleLlmScript');
define('LLM_MEMORY_PAGE_KEYWORD', 'moduleLlmMemory');
define('LLM_PROMPTS_PAGE_KEYWORD', 'moduleLlmPrompts');
define('LLM_PROMPT_LAB_PAGE_KEYWORD', 'ajax_llm_prompt_lab');
define('LLM_PROMPT_OWNER_STYLE_FIELD', 'style_field');
define('LLM_PROMPT_OWNER_SCRIPT', 'llm_script');
define('LLM_PROMPT_RUN_MODE_PLAYGROUND', 'playground');
define('LLM_PROMPT_RUN_MODE_BUILDER', 'builder');
define('LLM_PROMPT_RUN_MODE_COMPARE', 'compare');
define('LLM_PROMPT_META_KEY', 'prompt');
define('LLM_PROMPT_RUN_MODE_DATASET_EVAL', 'dataset_eval');

/* =========================================================================
 * CONVERSATION SOURCE TYPES (v1.3.0+)
 *
 * `llmConversations.id_llm_conversation_sources` is a foreign key to
 * `lookups.id` where `lookup_value` is one of these codes. The chat
 * sidebar (LlmService::getUserConversations) filters out anything that
 * is not 'chat' (or NULL, for legacy rows that pre-date v1.3.0).
 *
 * When adding a new producer that writes to `llmConversations`:
 *   1. Add its lookup row in `db/v{next}.sql` under type_code
 *      'llmConversationSourceType'.
 *   2. Add the matching `LLM_CONV_SOURCE_*` constant here.
 *   3. Pass that constant to `LlmService::createConversation()`.
 * ========================================================================= */

define('LLM_CONV_SOURCE_CHAT',           'chat');
define('LLM_CONV_SOURCE_PLAYGROUND',     'playground');
define('LLM_CONV_SOURCE_BUILDER',        'builder');
define('LLM_CONV_SOURCE_MEMORY',         'memory');
define('LLM_CONV_SOURCE_DATASET_EVAL',   'dataset_eval');
define('LLM_CONV_SOURCE_FORM',           'form');
define('LLM_CONV_SOURCE_SCRIPT',         'script');
define('LLM_CONV_SOURCE_DATASET_IMPORT', 'dataset_import');
define('LLM_CONV_SOURCE_FORM_INTERVIEW', 'form_interview');

/* =========================================================================
 * INTERVIEW OPTION LOOKUP TYPES (v1.6.0+)
 *
 * Lookup `type_code`s backing the CMS selects of the `llm_interview_*`
 * option fields on the `llmFormLogList` style. The stored field value is
 * the lookup_code; the rows are registered in `db/v1.6.0.sql`.
 * ========================================================================= */

define('LLM_LOOKUP_INTERVIEW_PROGRESS_LAYOUT', 'llmInterviewProgressLayouts');
define('LLM_LOOKUP_INTERVIEW_RETENTION',       'llmInterviewRetentionPolicies');
define('LLM_LOOKUP_INTERVIEW_CHAT_POSITION',   'llmInterviewChatPositions');
define('LLM_LOOKUP_INTERVIEW_CONFIRM',          'llmInterviewConfirmModes');

/* =========================================================================
 * EVALUATION TYPES
 * Scoring strategies used by the evaluation runner.
 * ========================================================================= */

define('LLM_EVAL_TYPE_PROGRAMMATIC', 'programmatic');
define('LLM_EVAL_TYPE_LLM_JUDGE', 'llm_judge');
define('LLM_EVAL_TYPE_HUMAN_REVIEW', 'human_review');

/* =========================================================================
 * FILE UPLOAD CONSTRAINTS
 * Enforced by LlmFileUploadService during chat attachment handling.
 * ========================================================================= */
define('LLM_MAX_FILE_SIZE', 10 * 1024 * 1024); // 10MB
// Hard API limit for vision prompts (e.g. GPUStack / OpenAI-compatible): "At most 4 image(s)".
define('LLM_MAX_FILES_PER_MESSAGE', 4); // Maximum files/images per chat/API message
// Script runs may collect more sources, then stitch into one labeled collage (1 API image).
define('LLM_MAX_SCRIPT_SOURCE_IMAGES', 12);
// Per-panel max edge in the collage (pixels). Kept high so panels stay readable.
define('LLM_SCRIPT_COLLAGE_CELL_MAX', 1024);

// Allowed file extensions by category
define('LLM_ALLOWED_IMAGE_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp']);
define('LLM_ALLOWED_DOCUMENT_EXTENSIONS', ['pdf', 'txt', 'md', 'csv', 'json', 'xml']);
define('LLM_ALLOWED_CODE_EXTENSIONS', ['py', 'js', 'php', 'html', 'css', 'sql', 'sh', 'yaml', 'yml']);
define('LLM_ALLOWED_EXTENSIONS', array_merge(
    LLM_ALLOWED_IMAGE_EXTENSIONS,
    LLM_ALLOWED_DOCUMENT_EXTENSIONS,
    LLM_ALLOWED_CODE_EXTENSIONS
));

// Allowed MIME types mapping (extension => allowed MIME types)
define('LLM_ALLOWED_MIME_TYPES', [
    // Images
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
    'gif' => ['image/gif'],
    'webp' => ['image/webp'],
    // Documents
    'pdf' => ['application/pdf'],
    'txt' => ['text/plain'],
    'md' => ['text/plain', 'text/markdown'],
    'csv' => ['text/csv', 'text/plain', 'application/csv'],
    'json' => ['application/json', 'text/plain'],
    'xml' => ['application/xml', 'text/xml', 'text/plain'],
    // Code files
    'py' => ['text/x-python', 'text/plain', 'application/x-python-code'],
    'js' => ['application/javascript', 'text/javascript', 'text/plain'],
    'php' => ['application/x-php', 'text/x-php', 'text/plain'],
    'html' => ['text/html', 'text/plain'],
    'css' => ['text/css', 'text/plain'],
    'sql' => ['application/sql', 'text/plain', 'text/x-sql'],
    'sh' => ['application/x-sh', 'text/x-shellscript', 'text/plain'],
    'yaml' => ['application/x-yaml', 'text/yaml', 'text/plain'],
    'yml' => ['application/x-yaml', 'text/yaml', 'text/plain'],
]);

/* =========================================================================
 * FILE TYPE CATEGORIES
 * Used by the React UI for icon selection and preview behavior.
 * ========================================================================= */

define('LLM_FILE_TYPE_IMAGE', 'image');
define('LLM_FILE_TYPE_DOCUMENT', 'document');
define('LLM_FILE_TYPE_CODE', 'code');

/* =========================================================================
 * MODEL CAPABILITY LISTS
 * Used by LlmModelCapabilities::isVisionModel() together with provider
 * heuristics (OpenAI / Anthropic) and substring patterns.
 * Stock OpenAI GET /v1/models does not return vision modality metadata.
 * ========================================================================= */

/** Exact model ids known to support vision (mostly GPUStack / local names) */
define('LLM_VISION_MODELS', [
    'internvl3-8b-instruct',
    'qwen3-vl-8b-instruct',
    'qwen3.8-27b',
    'qwen4-35b-a3b'
]);

/**
 * Case-insensitive substrings that imply vision when present in the raw model id.
 * Keep vendor-wide gpt-/claude- rules in LlmModelCapabilities / providers.
 */
define('LLM_VISION_MODEL_PATTERNS', [
    '-vl-',
    '-vl_',
    'vision',
    'internvl',
    'llava',
    'qwen2-vl',
    'qwen2.5-vl',
    'qwen3-vl',
    'minicpm-v',
    'phi-3-vision',
    'phi-4-multimodal',
]);

/** Speech-to-text models capable of transcribing audio via the Whisper API */
define('LLM_AUDIO_MODELS', [
    'faster-whisper-large-v3',
    'whisper-large-v3',
    'whisper-medium',
    'whisper-small'
]);

/** Embedding model name patterns (case-insensitive substring match); excluded from chat model lists */
define('LLM_EMBEDDING_MODEL_PATTERNS', [
    'embed',
    'embedding',
    'bge-',
    'e5-',
    'gte-',
    'nomic-embed',
    'jina-embed',
    'sentence-transformer',
    'instructor-',
    'text-embedding',
    'paraphrase-',
]);

/** Reranker model name patterns (case-insensitive substring match); excluded from chat model lists */
define('LLM_RERANKER_MODEL_PATTERNS', [
    'rerank',
    'reranker',
    'cross-encoder',
    'jina-reranker',
    'bge-reranker',
]);

define('LLM_MAX_AUDIO_SIZE', 25 * 1024 * 1024); // 25 MB — OpenAI Whisper API hard limit

/* =========================================================================
 * CACHE KEY PREFIXES
 * Used by LlmCacheManager for APCu key generation.
 * ========================================================================= */

define('LLM_CACHE_USER_CONVERSATIONS', 'llm_user_conversations');
define('LLM_CACHE_CONVERSATION_MESSAGES', 'llm_conversation_messages');
define('LLM_CACHE_RATE_LIMIT', 'llm_rate_limit');
define('LLM_CACHE_AVAILABLE_MODELS', 'llm_available_models');

/* =========================================================================
 * MODEL CAPABILITY FLAGS
 * Returned by LlmModelCapabilities::getModelCapabilities().
 * ========================================================================= */

define('LLM_CAPABILITY_VISION', 'vision');
define('LLM_CAPABILITY_TEXT', 'text');
define('LLM_CAPABILITY_CODE', 'code');
define('LLM_CAPABILITY_REASONING', 'reasoning');

/* =========================================================================
 * UI DEFAULTS
 * ========================================================================= */
define('LLM_DEFAULT_SUBMIT_LABEL', 'Send Message');
define('LLM_DEFAULT_NEW_CHAT_LABEL', 'New Conversation');

define('PAGE_LLM_CONFIG', 'sh_module_llm');

/* =========================================================================
 * LLM FORM STYLE CONSTANTS
 * Used by llmFormRecord / llmFormLog styles for data persistence.
 * ========================================================================= */
define('TRANSACTION_BY_LLM_FORM', 'by_llm_form');
define('LLM_FORM_DEFAULT_RESULT_FIELD', 'llm_result');
define('LLM_FORM_DEFAULT_META_FIELD', 'llm_result_meta');

/* =========================================================================
 * LLM MEMORY SUBSYSTEM
 * Constants for the per-user memory layer that persists facts across
 * conversations. Memory rules define extraction, storage, and triggers.
 * ========================================================================= */

define('ACTION_JOB_TYPE_LLM_MEMORY_UPDATE', 'llm_memory_update');
define('TRANSACTION_BY_LLM_MEMORY', 'by_llm_memory');
define('LLM_MEMORY_DEFAULT_KEY', 'global');
define('LLM_MEMORY_DEFAULT_STORAGE_MODE', 'both');
define('LLM_MEMORY_DEFAULT_TABLE', 'llm_memory');
define('LLM_MEMORY_DEFAULT_HISTORY_TABLE', 'llm_memory_history');
define('LLM_PROMPT_OWNER_MEMORY_RULE', 'llm_memory_rule');
define('LLM_MEMORY_SOURCE_FORM_ACTION', 'form_action_submit');
define('LLM_MEMORY_SOURCE_LLM_CHAT_FORM', 'llm_chat_form_submit');
/** v1.12.0: an answered llmChat message (the section's memory_rule_ids). */
define('LLM_MEMORY_SOURCE_LLM_CHAT_MESSAGE', 'llm_chat_message');
define('LLM_MEMORY_SOURCE_LOGIN', 'login');
define('LLM_MEMORY_SOURCE_PROFILE_NAME', 'profile_name_change');
define('LLM_MEMORY_SOURCE_ADMIN_MANUAL', 'admin_manual');
// a participant edits their own memory in the llmMemoryEditor style (no rule, no LLM call)
define('LLM_MEMORY_SOURCE_USER_EDIT', 'user_edit');
// Memory source types are lookups (lookup_code = source type, lookup_value = label). A plugin
// registers its own source with one lookup row; it labels what triggered a memory update.
define('LLM_LOOKUP_MEMORY_SOURCE_TYPE', 'llmMemorySourceType');
// Options of the CMS select `display_mode` of the llmMemoryEditor style (v1.10.0): the layout of
// the sections - sections (default), accordion, tabs, cards, flat. lookup_code = stored value.
define('LLM_LOOKUP_MEMORY_DISPLAY_MODE', 'llmMemoryDisplayMode');
// CMS field on every style that runs memory rules (forms, SurveyJS, LogList, llmChat, plugin
// styles): comma-separated memory rule ids; any rule can be picked; empty = off
define('LLM_MEMORY_FIELD_RULE_IDS', 'memory_rule_ids');
define('LLM_MEMORY_STATUS_APPLIED', 'applied');
define('LLM_MEMORY_STATUS_DUPLICATE', 'ignored_duplicate');
define('LLM_MEMORY_STATUS_STALE', 'ignored_stale');
define('LLM_MEMORY_STATUS_FAILED', 'failed');

/* =========================================================================
 * MODEL CAPABILITIES
 *
 * Model and file-type helpers live in the static class LlmModelCapabilities;
 * call LlmModelCapabilities::method() directly. It is loaded here so every
 * caller can rely on it.
 * ========================================================================= */

require_once __DIR__ . '/LlmModelCapabilities.php';

/* =========================================================================
 * LOCAL CONFIGURATION (optional)
 *
 * globals_untracked.php holds per-installation values that must never be
 * committed (LLM_SECRET_KEY, LLM_ALLOWED_API_HOSTS, ...). It is optional: a
 * fresh install, CI and the CLI workers load without it, and the plugin then
 * runs with its defaults (no master secret = API keys are stored as entered,
 * no host allow-list). Copy globals_untracked.default.php to
 * globals_untracked.php to configure it. Environment variables of the same
 * name work as well and need no file at all.
 * ========================================================================= */

if (is_file(__DIR__ . '/globals_untracked.php')) {
    require_once __DIR__ . '/globals_untracked.php';
}
?>
