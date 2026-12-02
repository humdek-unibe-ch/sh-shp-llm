<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

require_once __DIR__ . '/LlmResponseService.php';
require_once __DIR__ . '/prompt/LlmPromptAssetLoader.php';
require_once __DIR__ . '/LlmSafetyConfigService.php';
require_once __DIR__ . '/trace/LlmTraceHints.php';
require_once __DIR__ . '/LlmSystemMessages.php';
require_once __DIR__ . '/LlmPromptLayers.php';
require_once __DIR__ . '/LlmService.php';
require_once __DIR__ . '/LlmFormModeService.php';
require_once __DIR__ . '/LlmFloatingModeService.php';
require_once __DIR__ . '/LlmStrictConversationService.php';
require_once __DIR__ . '/LlmApiFormatterService.php';

/**
 * LLM Context Service
 * 
 * Handles context building for LLM API calls.
 * Centralizes the logic for:
 * - Building context messages from configuration
 * - Applying unified response schema (always JSON output with safety detection)
 * - Applying form mode context
 * - Applying floating mode context
 * - Applying strict conversation mode context
 * 
 * All responses use the unified JSON schema from LlmResponseService.
 * Safety detection is handled by the LLM via the schema's safety field.
 */
class LlmContextService
{
    private $model;
    private $form_mode_service;
    private $floating_mode_service;
    private $strict_conversation_service;
    private $api_formatter_service;
    private $response_service;
    private $services;
    private $progress_tracking_service;

    /**
     * Constructor
     * 
     * @param LlmChatModel $model The model instance for configuration
     * @param LlmFormModeService $form_mode_service Form mode service
     * @param LlmFloatingModeService $floating_mode_service Floating mode service
     * @param LlmStrictConversationService $strict_conversation_service Strict mode service
     * @param LlmApiFormatterService $api_formatter_service API formatter service
     * @param LlmProgressTrackingService $progress_tracking_service Progress tracking service (optional)
     * @param object|null $services SelfHelp services container (reads the global danger detection settings)
     */
    public function __construct(
        $model,
        $form_mode_service,
        $floating_mode_service,
        $strict_conversation_service,
        $api_formatter_service,
        $progress_tracking_service = null,
        $services = null
    ) {
        $this->services = $services;
        $this->model = $model;
        $this->form_mode_service = $form_mode_service;
        $this->floating_mode_service = $floating_mode_service;
        $this->strict_conversation_service = $strict_conversation_service;
        $this->api_formatter_service = $api_formatter_service;
        $this->progress_tracking_service = $progress_tracking_service;
        
        // Initialize unified response service
        $this->response_service = new LlmResponseService($model);
    }

    /**
     * Context service of a chat model, wired like LlmChatController (no progress tracking).
     */
    public static function forChatModel($model, $services)
    {
        $llm_service = new LlmService($services);
        return new self(
            $model,
            new LlmFormModeService(),
            new LlmFloatingModeService(),
            new LlmStrictConversationService($llm_service),
            new LlmApiFormatterService($services),
            null,
            $services
        );
    }

    /**
     * The context as tagged layers, in send order (v1.12.0): what buildContextMessages() sends, before
     * the merge, plus skipped layers for blocks a setting leaves out. The Prompts hub shows it.
     *
     * @param int|null $conversation_id Optional conversation ID for progress tracking
     * @param int|null $section_id Optional section ID for progress tracking
     * @return array Tagged layer messages
     */
    public function buildContextLayers($conversation_id = null, $section_id = null)
    {
        // Get base context from model configuration (author + media, tagged)
        $context_messages = $this->model->getParsedConversationContext();

        // Language rule: opt-in per chat (`llm_use_user_language`). Without
        // it the author context alone decides the answer language.
        if (method_exists($this->model, 'useUserLanguage') && $this->model->useUserLanguage()) {
            $context_messages = $this->applyLanguageContext($context_messages);
        } else {
            array_unshift(
                $context_messages,
                LlmPromptLayers::skipped(
                    LlmPromptLayers::LANGUAGE_RULE,
                    'Off: the section field llm_use_user_language is unchecked.'
                )
            );
        }

        // Build progress data if progress tracking is enabled
        $include_progress = $this->model->isProgressTrackingEnabled();
        $progress_data = [];
        if ($include_progress && $this->progress_tracking_service && $conversation_id && $section_id) {
            $progress_data = $this->buildProgressData($conversation_id, $section_id);
        }

        // Build danger detection config
        $danger_config = $this->buildDangerConfig();

        // ALWAYS apply unified response schema with safety detection
        // This is now mandatory - all responses must be structured JSON
        $context_messages = $this->response_service->buildResponseContext(
            $context_messages,
            $include_progress,
            $progress_data,
            $danger_config
        );

        // v1.3.0: when authors disabled the hint suggestion buttons on the
        // llmChat style, append a system instruction that tells the model
        // to skip `content.suggestions`. When hints stay on, emit a skipped
        // layer so the hub still shows the block.
        $context_messages = $this->applySuppressSuggestionsContext($context_messages);

        // Mode instructions stack: each builder prepends its own system message, so
        // every enabled mode takes effect. Applied form -> floating -> strict, which
        // leaves the strict guardrail first, then floating, then form, then the rest.
        // When a mode is off, a skipped layer is unshifted at the same place.
        if ($this->model->isFormModeEnabled()) {
            $context_messages = $this->form_mode_service->buildFormModeContext($context_messages);
        } else {
            array_unshift(
                $context_messages,
                LlmPromptLayers::skipped(
                    LlmPromptLayers::CHAT_FORM_MODE,
                    'Off: enable_form_mode is unchecked.'
                )
            );
        }

        if ($this->model->isFloatingButtonEnabled()) {
            $context_messages = $this->floating_mode_service->buildFloatingModeContext($context_messages);
        } else {
            array_unshift(
                $context_messages,
                LlmPromptLayers::skipped(
                    LlmPromptLayers::CHAT_FLOATING_MODE,
                    'Off: enable_floating_button is unchecked.'
                )
            );
        }

        if ($this->model->shouldApplyStrictMode()) {
            $context_messages = $this->strict_conversation_service->buildStrictModeContext(
                $context_messages,
                $this->model->getConversationContext()
            );
        } else {
            $strict_reason = (method_exists($this->model, 'isStrictConversationModeEnabled')
                && $this->model->isStrictConversationModeEnabled()
                && !$this->model->hasConversationContext())
                ? 'Off: the chat has no context.'
                : 'Off: strict_conversation_mode is unchecked.';
            array_unshift(
                $context_messages,
                LlmPromptLayers::skipped(LlmPromptLayers::CHAT_STRICT_MODE, $strict_reason)
            );
        }

        return $context_messages;
    }

    /**
     * Build the complete context messages based on configuration
     *
     * Layers, in the order they are applied:
     * 1. Basic context - the parsed conversation context
     * 2. Language rule (only when `llm_use_user_language` is enabled)
     * 3. Unified response schema with safety detection (ALWAYS applied)
     * 4. "No suggestions" instruction (only when hint suggestions are disabled)
     * 5. Form mode, floating mode and strict conversation mode (the latter only when
     *    enabled and the chat has context). They are independent: every enabled mode
     *    applies. Each prepends its system message and they run form -> floating ->
     *    strict, so the strict guardrail ends up first, then floating, then form.
     *
     * @param int|null $conversation_id Optional conversation ID for progress tracking
     * @param int|null $section_id Optional section ID for progress tracking
     * @return array Context messages: the system layers merged into one system message (v1.12.0)
     */
    public function buildContextMessages($conversation_id = null, $section_id = null)
    {
        // One system message: the layers in the order they now stand (v1.12.0)
        return LlmSystemMessages::merge($this->buildContextLayers($conversation_id, $section_id));
    }

    /**
     * Build danger detection configuration
     *
     * Danger detection is always on: the keywords come from the section, else the
     * global LLM settings, else the built-in defaults (LlmSafetyConfigService).
     *
     * @return array Danger config with 'enabled' and 'keywords' keys
     */
    private function buildDangerConfig()
    {
        $safety_config = new LlmSafetyConfigService($this->services, $this->model);
        return ['enabled' => true, 'keywords' => $safety_config->getKeywords()];
    }

    /**
     * Append the "no quick-reply suggestions" instruction when the chat
     * disables `enable_hint_suggestions`.
     *
     * The asset key `core.response.suppress_suggestions` (see
     * `assets/prompts/core/response/suppress-suggestions.md`) tells the
     * model to leave `content.suggestions` empty / absent so we neither
     * pay tokens for them nor confuse the user with phantom "tap one of
     * the options below" copy. (The React layer remaps the schema's
     * `content.suggestions` into `next_step.suggestions` for rendering;
     * both layers honour this flag.)
     *
     * No-op when the model implementation does not declare the getter
     * (e.g. when running through Prompt Lab runtimes that mimic
     * `LlmChatModel`), or when suggestions remain enabled.
     *
     * @param array $context_messages
     * @return array
     */
    private function applySuppressSuggestionsContext(array $context_messages)
    {
        if (!method_exists($this->model, 'isHintSuggestionsEnabled')) {
            return $context_messages;
        }
        if ($this->model->isHintSuggestionsEnabled()) {
            $context_messages[] = LlmPromptLayers::skipped(
                LlmPromptLayers::CHAT_SUPPRESS_SUGGESTIONS,
                'Not added: quick replies are on (enable_hint_suggestions).'
            );
            return $context_messages;
        }
        try {
            $loader = new LlmPromptAssetLoader();
            $instruction = $loader->load('core.response.suppress_suggestions');
        } catch (\Throwable $e) {
            // Asset missing in tests / partial installs: silently skip.
            return $context_messages;
        }
        $context_messages[] = LlmPromptLayers::tag([
            'role' => 'system',
            'content' => $instruction,
        ], LlmPromptLayers::CHAT_SUPPRESS_SUGGESTIONS);
        return $context_messages;
    }

    /**
     * Apply language-specific context adaptations
     *
     * Adds the language rule (LlmLanguageUtility::buildLanguageRule()) before the author context.
     * It decides the answer language; the author's spelling / tone rules still apply.
     *
     * @param array $context_messages Original context messages
     * @return array Modified context messages with language instruction as first entry
     */
    private function applyLanguageContext($context_messages)
    {
        // Get user's language preference
        $user_language = $this->model->getContextLanguage();

        require_once __DIR__ . '/LlmLanguageUtility.php';
        $language_context = LlmPromptLayers::tag([
            'role' => 'system',
            'content' => LlmLanguageUtility::buildLanguageRule($user_language, 'all responses')
        ], LlmPromptLayers::LANGUAGE_RULE);
        // Code text plus the language name: the request trace stores it once for all users
        LlmTraceHints::share($language_context['content']);

        // Add as the very first context message
        array_unshift($context_messages, $language_context);

        return $context_messages;
    }

    /**
     * Build progress data for structured response context
     *
     * @param int $conversation_id Conversation ID
     * @param int $section_id Section ID
     * @return array Progress data array
     */
    private function buildProgressData($conversation_id, $section_id)
    {
        $context = $this->model->getConversationContext();
        $topics = $this->progress_tracking_service->extractTopicsFromContext($context);

        if (empty($topics)) {
            return [];
        }

        // Get confirmed topics
        $confirmed_topics = $this->progress_tracking_service->getConfirmedTopicIds($conversation_id, $section_id);

        // Get current progress
        $existing_progress = $this->progress_tracking_service->getConversationProgress($conversation_id, $section_id);
        $current_progress = $existing_progress ? (float)$existing_progress['progress_percentage'] : 0;

        // Get context language
        $context_language = $this->model->getContextLanguage();

        return [
            'topics' => $topics,
            'current_progress' => $current_progress,
            'context_language' => $context_language,
            'confirmed_topics' => $confirmed_topics
        ];
    }

    /**
     * Build API-ready messages array
     * 
     * Combines context messages with conversation messages and formats
     * them for the LLM API call.
     * 
     * @param array $conversation_messages Messages from the conversation
     * @param int|null $conversation_id Optional conversation ID for progress tracking
     * @param int|null $section_id Optional section ID for progress tracking
     * @return array Messages formatted for API
     */
    public function buildApiMessages($conversation_messages, $conversation_id = null, $section_id = null)
    {
        $context_messages = $this->buildContextMessages($conversation_id, $section_id);
        $model = $this->model->getConfiguredModel();
        
        return $this->api_formatter_service->convertToApiFormat(
            $conversation_messages,
            $model,
            $context_messages
        );
    }

    /**
     * Get the context messages for tracking/audit purposes
     * 
     * @return array Context messages
     */
    public function getContextForTracking()
    {
        return $this->buildContextMessages();
    }

    /**
     * Check if form mode is enabled
     * 
     * @return bool
     */
    public function isFormModeEnabled()
    {
        return $this->model->isFormModeEnabled();
    }

    /**
     * Get the configured model
     * 
     * @return string
     */
    public function getConfiguredModel()
    {
        return $this->model->getConfiguredModel();
    }
}
?>
