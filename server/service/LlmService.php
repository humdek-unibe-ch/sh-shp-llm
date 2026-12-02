<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */
?>
<?php

require_once __DIR__ . '/base/BaseLlmService.php';
require_once __DIR__ . '/provider/LlmProviderRegistry.php';
require_once __DIR__ . '/validation/LlmValidator.php';
require_once __DIR__ . '/exception/LlmException.php';
require_once __DIR__ . '/exception/LlmValidationException.php';
require_once __DIR__ . '/exception/LlmRateLimitException.php';
require_once __DIR__ . '/exception/LlmApiException.php';
require_once __DIR__ . '/LlmSystemMessages.php';

/**
 * Main LLM Service
 * 
 * Core service for LLM chat functionality. Handles:
 * - Conversation management (CRUD operations)
 * - Message management
 * - LLM API integration
 * - Rate limiting
 * 
 * Extends BaseLlmService for common functionality.
 * 
 * @package LLM Plugin
 */
class LlmService extends BaseLlmService
{
    /** @var LlmProviderInterface Current LLM provider */
    protected $provider;

    /* =========================================================================
     * CONSTRUCTOR
     * ========================================================================= */

    /**
     * Constructor
     * 
     * @param object $services SelfHelp services container
     */
    public function __construct($services)
    {
        parent::__construct($services);

        $config = $this->getLlmConfig();
        $this->provider = LlmProviderRegistry::getProviderForUrl($config['llm_base_url']);
    }

    /**
     * Get provider for a specific server config
     *
     * @param array $server Server config with base_url
     * @return LlmProviderInterface
     */
    private function getProviderForServer($server)
    {
        return LlmProviderRegistry::getProviderForUrl($server['base_url']);
    }

    /**
     * Whether a (possibly scoped) model supports vision on its resolved provider.
     *
     * @param string $model
     * @return bool
     */
    public function modelSupportsVision($model)
    {
        require_once __DIR__ . '/LlmModelCapabilities.php';

        $resolved = $this->resolveModelServer($model);
        $provider = $this->getProviderForServer($resolved['server']);
        return LlmModelCapabilities::isVisionModel($model, $provider);
    }
    
    /**
     * Get the current provider instance
     * 
     * @return LlmProviderInterface Current provider
     */
    public function getProvider()
    {
        return $this->provider;
    }

    /* =========================================================================
     * CONFIGURATION
     * ========================================================================= */


    /* =========================================================================
     * GUEST ISOLATION
     *
     * Every anonymous visitor shares one account (GUEST_USER_ID). Rows owned
     * by that id are therefore scoped to the visitor's own browser session so
     * a guest never sees, continues or deletes another guest's conversation
     * and every new guest starts with an empty chat.
     * ========================================================================= */

    /** Session key listing the conversation ids this guest session started */
    const GUEST_SESSION_KEY = 'llm_guest_conversations';

    /** Most conversation ids remembered per guest session */
    const GUEST_SESSION_MAX_CONVERSATIONS = 50;

    /** Rate-limit bucket shared by all guest sessions (site-wide ceiling) */
    const GUEST_GLOBAL_RATE_BUCKET = 'guest_global';

    /**
     * Whether the user is the shared guest account.
     *
     * @param int|string|null $user_id User ID
     * @return bool
     */
    public function isGuestUser($user_id)
    {
        return (int)$user_id === (int)GUEST_USER_ID;
    }

    /**
     * Conversation ids the current guest session started.
     *
     * @return int[]
     */
    private function getGuestConversationIds()
    {
        $ids = $_SESSION[self::GUEST_SESSION_KEY] ?? [];
        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * Remember a conversation as belonging to the current guest session.
     *
     * @param int $conversation_id Conversation ID
     */
    private function registerGuestConversation($conversation_id)
    {
        $ids = $this->getGuestConversationIds();
        $ids[] = (int)$conversation_id;
        $_SESSION[self::GUEST_SESSION_KEY] = array_slice(array_values(array_unique($ids)), -self::GUEST_SESSION_MAX_CONVERSATIONS);
    }

    /**
     * Rate-limit bucket id for a user. Guests get one bucket per browser
     * session so one visitor cannot use up the limit of all the others.
     *
     * @param int|string $user_id User ID
     * @return int|string
     */
    private function getRateLimitBucket($user_id)
    {
        if (!$this->isGuestUser($user_id)) {
            return $user_id;
        }
        return 'guest_' . substr(hash('sha256', (string)session_id()), 0, 16);
    }

    /**
     * Current-minute usage of the site-wide guest bucket.
     *
     * @return array Rate limit data
     */
    private function getGuestGlobalRateData()
    {
        $data = $this->cacheManager->getRateLimitData(self::GUEST_GLOBAL_RATE_BUCKET);
        if (!$data || $this->cacheManager->shouldResetRateLimit($data)) {
            $data = $this->cacheManager->initRateLimitData();
        }
        return $data;
    }

    /* =========================================================================
     * RATE LIMITING
     * ========================================================================= */

    /**
     * Check rate limiting for a user
     * 
     * @param int $user_id User ID
     * @return array Rate limit data
     * @throws LlmRateLimitException If rate limit exceeded
     */
    public function checkRateLimit($user_id)
    {
        $bucket = $this->getRateLimitBucket($user_id);
        $rate_data = $this->cacheManager->getRateLimitData($bucket);
        
        if (!$rate_data || $this->cacheManager->shouldResetRateLimit($rate_data)) {
            $rate_data = $this->cacheManager->initRateLimitData();
        }

        // Check requests per minute limit
        if ($rate_data['requests'] >= LLM_RATE_LIMIT_REQUESTS_PER_MINUTE) {
            throw LlmRateLimitException::requestsPerMinute(LLM_RATE_LIMIT_REQUESTS_PER_MINUTE);
        }

        // Check concurrent conversations limit
        if (count($rate_data['conversations']) >= LLM_RATE_LIMIT_CONCURRENT_CONVERSATIONS) {
            throw LlmRateLimitException::concurrentConversations(LLM_RATE_LIMIT_CONCURRENT_CONVERSATIONS);
        }

        // All guest sessions together draw from one site-wide budget
        if ($this->isGuestUser($user_id)
            && $this->getGuestGlobalRateData()['requests'] >= LLM_RATE_LIMIT_GUEST_GLOBAL_REQUESTS_PER_MINUTE) {
            throw new LlmRateLimitException(
                'The assistant is busy right now. Please try again in a minute.',
                LLM_RATE_LIMIT_COOLDOWN_SECONDS,
                ['limit_type' => 'guest_global', 'limit' => LLM_RATE_LIMIT_GUEST_GLOBAL_REQUESTS_PER_MINUTE]
            );
        }

        return $rate_data;
    }

    /**
     * Update rate limiting data
     * 
     * @param int $user_id User ID
     * @param array|null $rate_data Existing rate data (optional)
     * @param int|null $conversation_id Conversation ID to track (optional)
     * @return void
     */
    public function updateRateLimit($user_id, $rate_data = null, $conversation_id = null)
    {
        $bucket = $this->getRateLimitBucket($user_id);

        // If rate_data is not provided, get it from cache
        if ($rate_data === null) {
            $rate_data = $this->cacheManager->getRateLimitData($bucket);

            // If no cached data exists, initialize it
            if (!$rate_data || $this->cacheManager->shouldResetRateLimit($rate_data)) {
                $rate_data = $this->cacheManager->initRateLimitData();
            }
        }

        // Increment request count
        if (!isset($rate_data['requests'])) {
            $rate_data['requests'] = 0;
        }
        $rate_data['requests']++;

        // Initialize conversations array if it doesn't exist
        if (!isset($rate_data['conversations'])) {
            $rate_data['conversations'] = [];
        }

        // Add conversation if provided and not already in the list
        if ($conversation_id && !in_array($conversation_id, $rate_data['conversations'])) {
            $rate_data['conversations'][] = $conversation_id;
        }

        $this->cacheManager->setRateLimitData($bucket, $rate_data);

        if ($this->isGuestUser($user_id)) {
            $global_data = $this->getGuestGlobalRateData();
            $global_data['requests']++;
            $this->cacheManager->setRateLimitData(self::GUEST_GLOBAL_RATE_BUCKET, $global_data);
        }
    }

    /**
     * Count one speech-to-text request against the user's own per-minute
     * budget (a bucket separate from the chat one, see
     * LLM_RATE_LIMIT_SPEECH_REQUESTS_PER_MINUTE). Check and count are one
     * step: the request is counted the moment it is allowed.
     *
     * @param int $user_id User ID
     * @return void
     * @throws LlmRateLimitException If the budget for this minute is used up
     */
    public function consumeSpeechRateLimit($user_id)
    {
        $bucket = 'speech_' . $this->getRateLimitBucket($user_id);
        $rate_data = $this->cacheManager->getRateLimitData($bucket);

        if (!$rate_data || $this->cacheManager->shouldResetRateLimit($rate_data)) {
            $rate_data = $this->cacheManager->initRateLimitData();
        }
        if ($rate_data['requests'] >= LLM_RATE_LIMIT_SPEECH_REQUESTS_PER_MINUTE) {
            throw new LlmRateLimitException(
                'Too many voice recordings. Please wait a minute and try again.',
                LLM_RATE_LIMIT_COOLDOWN_SECONDS,
                ['limit_type' => 'speech_requests_per_minute', 'limit' => LLM_RATE_LIMIT_SPEECH_REQUESTS_PER_MINUTE]
            );
        }

        $rate_data['requests']++;
        $this->cacheManager->setRateLimitData($bucket, $rate_data);
    }

    /* =========================================================================
     * CONVERSATION MANAGEMENT
     * ========================================================================= */

    /**
     * Create a new conversation
     *
     * The optional `$source_type` parameter (added in v1.3.0) tags the
     * conversation with a `llmConversationSourceType` lookup so that the
     * user-facing chat sidebar — which reads via `getUserConversations()` —
     * can hide rows produced by back-end-only flows (Prompt Lab playground,
     * builder, memory worker, dataset eval, etc.).
     *
     * Pass `LLM_CONV_SOURCE_CHAT` (or omit) for user-visible chat
     * conversations. Pass one of the other `LLM_CONV_SOURCE_*` constants
     * declared in `globals.php` for back-end producers.
     *
     * @param int $user_id User ID
     * @param string|null $title Conversation title
     * @param string|null $model Model name
     * @param float|null $temperature Temperature setting
     * @param int|null $max_tokens Max tokens setting
     * @param int|null $section_id Section ID for multi-section pages
     * @param string|null $source_type One of the `llmConversationSourceType` lookup_codes (e.g. 'chat', 'playground', 'builder', 'memory'). Defaults to `chat` when omitted.
     * @return int New conversation ID
     */
    public function createConversation($user_id, $title = null, $model = null, $temperature = null, $max_tokens = null, $section_id = null, $source_type = null)
    {
        $config = $this->getLlmConfig();
        $modelValue = $model ?: $config['llm_default_model'];
        $modelValue = $this->normalizeModelIdentifierForStorage($modelValue, $config);

        $data = [
            'id_users' => $user_id,
            'id_sections' => $section_id,
            'title' => $title ?: 'New Conversation',
            'model' => $modelValue,
            'temperature' => LlmValidator::temperature($temperature, $config['llm_temperature']),
            'max_tokens' => LlmValidator::maxTokens($max_tokens, $config['llm_max_tokens'])
        ];

        // Tag the conversation with its producer so `getUserConversations`
        // can filter chat vs. back-end conversations. Falls back to NULL
        // when the lookup is missing (legacy databases without v1.3.0).
        $source_lookup_id = $this->resolveConversationSourceLookupId($source_type ?: LLM_CONV_SOURCE_CHAT);
        if ($source_lookup_id) {
            $data['id_llm_conversation_sources'] = $source_lookup_id;
        }

        $conversation_id = $this->db->insert('llmConversations', $data);

        // A guest only ever sees the conversations its own session created
        if ($this->isGuestUser($user_id)) {
            $this->registerGuestConversation($conversation_id);
        }

        // Clear user cache using cache manager
        $this->cacheManager->clearUserCache($user_id);

        // Log transaction using trait
        $this->logTransaction(transactionTypes_insert, 'llmConversations', $conversation_id, $user_id, 'New conversation created');

        return $conversation_id;
    }

    /**
     * Resolve conversation for an interactive chat turn.
     *
     * Policy (section owns the model):
     * - Callers must pass the CMS/section configured model (not a client POST value).
     * - Missing conversation_id → always create a fresh thread with that model.
     * - Existing thread whose stored model no longer matches the section model →
     *   create a fresh thread (never resume another topic via getOrCreate).
     * - Matching thread → continue it; API calls should use the row's stored model
     *   (same as section model after normalize) for server-scoped routing.
     *
     * Do not use this for backend producers (forms sticky-thread, evals, memory).
     * Those use getOrCreateConversationForModel().
     *
     * @param int $user_id
     * @param int|null $conversation_id
     * @param array $rate_data
     * @param string $model Section-configured model (from getConfiguredModel())
     * @param float|null $temperature
     * @param int|null $max_tokens
     * @param int|null $section_id
     * @return array{conversation_id:int|string,is_new:bool}
     * @throws Exception If conversation not found or limit exceeded
     */
    public function resolveConversation($user_id, $conversation_id, $rate_data, $model, $temperature = null, $max_tokens = null, $section_id = null)
    {
        $is_new = false;
        $config = $this->getLlmConfig();
        $normalizedModel = $this->normalizeModelIdentifierForStorage($model, $config);

        if (!$conversation_id) {
            $this->validateConcurrentConversationLimit($rate_data);
            // Always start a fresh thread — do not resume the latest chat for
            // this model (that reattached unrelated prior topics).
            $conversation_id = $this->createConversation(
                $user_id,
                null,
                $normalizedModel,
                $temperature,
                $max_tokens,
                $section_id
            );
            $is_new = true;
        } else {
            $existing = $this->getConversation($conversation_id, $user_id, $section_id);
            if (!$existing) {
                throw new LlmException('Conversation not found', 404);
            }

            $existingModel = $existing['model'];
            $parsed = $this->parseScopedModelId($normalizedModel);
            $rawModel = $parsed['model'] ?? $normalizedModel;
            $modelMatches = ($existingModel === $normalizedModel || $existingModel === $rawModel);

            if (!$modelMatches) {
                $this->validateConcurrentConversationLimit($rate_data);
                // Model changed (e.g. UNIBE → Anthropic): new empty conversation.
                // Never getOrCreate the previous Anthropic/OpenAI thread.
                $conversation_id = $this->createConversation(
                    $user_id,
                    null,
                    $normalizedModel,
                    $temperature,
                    $max_tokens,
                    $section_id
                );
                $is_new = true;
            }
        }

        return [
            'conversation_id' => $conversation_id,
            'is_new' => $is_new
        ];
    }

    /**
     * Validate concurrent conversation limit before creating a new one
     *
     * @param array $rate_data Rate limit data
     * @throws Exception If limit exceeded
     */
    private function validateConcurrentConversationLimit($rate_data)
    {
        $conversations = $rate_data['conversations'] ?? [];
        if (count($conversations) >= LLM_RATE_LIMIT_CONCURRENT_CONVERSATIONS) {
            throw LlmRateLimitException::concurrentConversations(LLM_RATE_LIMIT_CONCURRENT_CONVERSATIONS);
        }
    }

    /**
     * Update conversation title for new conversations
     *
     * @param int $conversation_id Conversation ID
     * @param int $user_id User ID
     * @param string $first_message First message content (used to generate title)
     */
    public function updateNewConversationTitle($conversation_id, $user_id, $first_message)
    {
        $title = $this->generateConversationTitle($first_message);
        $this->updateConversation($conversation_id, $user_id, ['title' => $title]);
    }

    /**
     * Generate a conversation title based on the first message
     *
     * @param string $message Message content
     * @return string Generated title
     */
    private function generateConversationTitle($message)
    {
        $clean_message = trim($message);
        $clean_message = preg_replace('/[?!.,;:]+$/', '', $clean_message);

        $words = explode(' ', $clean_message);
        $title_words = array_slice($words, 0, 8);
        $title = implode(' ', $title_words);
        $title = ucfirst($title);

        if (strlen($title) > 50) {
            $shortened = substr($title, 0, 47);
            $last_space = strrpos($shortened, ' ');
            if ($last_space !== false) {
                $title = substr($shortened, 0, $last_space) . '...';
            } else {
                $title = substr($title, 0, 47) . '...';
            }
        }

        if (strlen($title) < 3) {
            $title = 'New Conversation';
        }

        return $title;
    }

    /**
     * Resume or create a sticky conversation for a backend producer.
     *
     * Returns the most recent conversation for this user/model/section, or
     * creates one. Intended for non-chat flows that want one durable thread
     * per model (llmForm, evals, some auto-start helpers).
     *
     * Interactive chat must use resolveConversation() instead — resuming the
     * latest thread there mixed unrelated topics across model switches.
     *
     * @param int $user_id User ID
     * @param string $model Model name (usually section-configured)
     * @param float|null $temperature Temperature setting
     * @param int|null $max_tokens Max tokens setting
     * @param int|null $section_id Section ID
     * @param string|null $source_type Conversation source tag (see createConversation()). Defaults to chat.
     * @return int Conversation ID
     */
    public function getOrCreateConversationForModel($user_id, $model, $temperature = null, $max_tokens = null, $section_id = null, $source_type = null)
    {
        $config = $this->getLlmConfig();
        $model = $this->normalizeModelIdentifierForStorage($model, $config);

        // Try to find an existing conversation for this model within the same section
        $existing_conversations = $this->getUserConversations($user_id, 1, $model, $section_id);

        if (!empty($existing_conversations)) {
            return $existing_conversations[0]['id'];
        }

        // No existing conversation found, create a new one
        return $this->createConversation($user_id, null, $model, $temperature, $max_tokens, $section_id, $source_type);
    }

    /**
     * Get user conversations
     * 
     * @param int $user_id User ID
     * @param int $limit Maximum number of conversations
     * @param string|null $model Filter by model name
     * @param int|null $section_id Filter by section ID
     * @return array Array of conversation records
     */
    public function getUserConversations($user_id, $limit = LLM_DEFAULT_CONVERSATION_LIMIT, $model = null, $section_id = null)
    {
        // Normalize the model so lookups match what createConversation stored
        if ($model) {
            $model = $this->normalizeModelIdentifierForStorage($model);
        }

        // Guests only see conversations started by their own session; the
        // per-user cache is shared by every guest, so it is bypassed for them.
        $is_guest = $this->isGuestUser($user_id);
        $guest_ids = $is_guest ? $this->getGuestConversationIds() : [];
        if ($is_guest && empty($guest_ids)) {
            return [];
        }

        $cache_params = ['limit' => $limit];
        if ($model) {
            $cache_params['model'] = $model;
        }
        if ($section_id) {
            $cache_params['section_id'] = $section_id;
        }
        // The chat-only filter changes the result set, so fold the chat
        // source lookup id into the cache key. Otherwise admin tools that
        // share the same user_id could see stale cross-source data.
        $chat_source_id = $this->resolveConversationSourceLookupId(LLM_CONV_SOURCE_CHAT);
        if ($chat_source_id) {
            $cache_params['chat_only'] = (int)$chat_source_id;
        }

        $cached = $is_guest ? false : $this->cacheManager->get(LLM_CACHE_USER_CONVERSATIONS, $user_id, $cache_params);

        if ($cached !== false) {
            return $cached;
        }

        $sql = "SELECT id, id_sections, title, model, created_at, updated_at, blocked, blocked_reason, blocked_at
                FROM llmConversations
                WHERE id_users = :id_user AND deleted = 0";
        $params = [':id_user' => $user_id];

        if ($is_guest) {
            $placeholders = [];
            foreach ($guest_ids as $i => $guest_conversation_id) {
                $placeholders[] = ':guest_id_' . $i;
                $params[':guest_id_' . $i] = $guest_conversation_id;
            }
            $sql .= " AND id IN (" . implode(', ', $placeholders) . ")";
        }

        // Hide back-end-only producers (playground, builder, memory, ...)
        // from the user-facing chat sidebar. Rows tagged 'chat' OR with a
        // NULL source (legacy / pre-v1.3.0) are included for backward
        // compatibility — see CHANGELOG v1.3.0 / `id_llm_conversation_sources`.
        if ($chat_source_id) {
            $sql .= " AND (id_llm_conversation_sources IS NULL OR id_llm_conversation_sources = :chat_source_id)";
            $params[':chat_source_id'] = $chat_source_id;
        }

        if ($model) {
            $parsed = $this->parseScopedModelId($model);
            $rawModel = $parsed['model'] ?? $model;
            if ($rawModel !== $model) {
                $sql .= " AND (model = :model OR model = :raw_model)";
                $params[':model'] = $model;
                $params[':raw_model'] = $rawModel;
            } else {
                $sql .= " AND model = :model";
                $params[':model'] = $model;
            }
        }

        if ($section_id) {
            $sql .= " AND id_sections = :section_id";
            $params[':section_id'] = $section_id;
        }

        $sql .= " ORDER BY updated_at DESC LIMIT " . (int)$limit . ";";

        $conversations = $this->db->query_db($sql, $params);

        if (!$is_guest) {
            $this->cacheManager->set(LLM_CACHE_USER_CONVERSATIONS, $user_id, $conversations, $cache_params);
        }
        return $conversations;
    }

    /**
     * Resolve a `llmConversationSourceType` lookup_code to its lookup id.
     *
     * Returns `null` if the lookup row is missing (e.g. a database that has
     * not yet run the v1.3.0 migration). Callers must treat `null` as
     * "do not write the column" so legacy schemas keep working.
     *
     * Results are memoised for the lifetime of the request to avoid
     * hitting the lookup cache on every conversation insert.
     *
     * @param string $source_code One of the LLM_CONV_SOURCE_* constants.
     * @return int|null
     */
    private function resolveConversationSourceLookupId($source_code)
    {
        static $cache = [];
        if (empty($source_code)) {
            return null;
        }
        if (array_key_exists($source_code, $cache)) {
            return $cache[$source_code];
        }
        try {
            $id = $this->db->get_lookup_id_by_value('llmConversationSourceType', $source_code);
        } catch (\Throwable $e) {
            $id = null;
        }
        $cache[$source_code] = $id ? (int)$id : null;
        return $cache[$source_code];
    }

    /**
     * Get a specific conversation
     * 
     * @param int $conversation_id Conversation ID
     * @param int $user_id User ID
     * @param int|null $section_id Optional section ID to verify ownership
     * @return array|null Conversation data or null if not found
     */
    public function getConversation($conversation_id, $user_id, $section_id = null)
    {
        // A guest owns only the conversations its own session started
        if ($this->isGuestUser($user_id) && !in_array((int)$conversation_id, $this->getGuestConversationIds(), true)) {
            return null;
        }

        $sql = "SELECT * FROM llmConversations WHERE id = ? AND id_users = ? AND deleted = 0";
        $params = [$conversation_id, $user_id];

        if ($section_id !== null) {
            $sql .= " AND id_sections = ?";
            $params[] = $section_id;
        }

        $conversation = $this->db->query_db_first($sql, $params);

        return $conversation ?: null;
    }

    /**
     * Update conversation
     * 
     * @param int $conversation_id Conversation ID
     * @param int $user_id User ID
     * @param array $data Data to update
     * @return bool Success
     * @throws LlmException If conversation not found
     */
    public function updateConversation($conversation_id, $user_id, $data)
    {
        // Verify ownership
        $conversation = $this->getConversation($conversation_id, $user_id);
        if (!$conversation) {
            throw new LlmException('Conversation not found or access denied', 404);
        }

        $allowed_fields = ['title', 'model', 'temperature', 'max_tokens'];
        $update_data = [];

        foreach ($allowed_fields as $field) {
            if (isset($data[$field])) {
                // Apply validation for specific fields
                if ($field === 'temperature') {
                    $update_data[$field] = LlmValidator::temperature($data[$field]);
                } elseif ($field === 'max_tokens') {
                    $update_data[$field] = LlmValidator::maxTokens($data[$field]);
                } else {
                    $update_data[$field] = $data[$field];
                }
            }
        }

        if (!empty($update_data)) {
            $this->db->update_by_ids('llmConversations', $update_data, ['id' => $conversation_id]);

            // Clear cache
            $this->cacheManager->clearConversationMessageCache($conversation_id);

            // Log transaction
            $this->logTransaction(transactionTypes_update, 'llmConversations', $conversation_id, $user_id, 'Conversation updated: ' . json_encode($update_data));
        }

        return true;
    }

    /**
     * Delete conversation (soft delete)
     * 
     * @param int $conversation_id Conversation ID
     * @param int $user_id User ID
     * @param int|null $section_id Only a conversation of this section (a chat
     *        section must not delete e.g. a form interview transcript)
     * @return bool Success
     * @throws LlmException If conversation not found
     */
    public function deleteConversation($conversation_id, $user_id, $section_id = null)
    {
        // Verify ownership
        $conversation = $this->getConversation($conversation_id, $user_id, $section_id);
        if (!$conversation) {
            throw new LlmException('Conversation not found or access denied', 404);
        }

        // Soft delete conversation
        $this->db->update_by_ids('llmConversations', ['deleted' => 1], ['id' => $conversation_id]);

        // Soft delete all messages
        $this->db->update_by_ids('llmMessages', ['deleted' => 1], ['id_llmConversations' => $conversation_id]);

        // Clear cache
        $this->cacheManager->clearUserCache($user_id);

        // Log transaction
        $this->logTransaction(transactionTypes_delete, 'llmConversations', $conversation_id, $user_id, 'Conversation deleted');

        return true;
    }

    /* =========================================================================
     * MESSAGE MANAGEMENT
     * ========================================================================= */

    /**
     * Add a message to a conversation
     *
     * @param int $conversation_id Conversation ID
     * @param string $role Message role (user/assistant/system)
     * @param string $content Message content (must be clean text only)
     * @param array|string|null $attachments File attachments metadata
     * @param string|null $model AI model used
     * @param int|null $tokens_used Token count (total)
     * @param array|null $raw_response Raw API response data
     * @param array|null $sent_context Context messages sent with this message
     * @param string|null $reasoning Optional reasoning from LLM
     * @param bool $is_validated Whether the message passed schema validation (default: true)
     * @param array|null $request_payload The request payload sent to LLM API (for debugging)
     * @param int|null $prompt_tokens Prompt / input tokens (nullable; new writes only)
     * @param int|null $completion_tokens Completion / output tokens (nullable; new writes only)
     * @return int Message ID
     * @throws LlmValidationException If content is invalid
     * @throws LlmException If conversation not found
     */
    public function addMessage($conversation_id, $role, $content, $attachments = null, $model = null, $tokens_used = null, $raw_response = null, $sent_context = null, $reasoning = null, $is_validated = true, $request_payload = null, $prompt_tokens = null, $completion_tokens = null)
    {
        // Validate content
        $content = LlmValidator::messageContent($content);
        $role = LlmValidator::role($role);

        // Verify conversation exists
        $conversation = $this->db->query_db_first(
            "SELECT id_users FROM llmConversations WHERE id = ?",
            [$conversation_id]
        );

        if (!$conversation) {
            throw new LlmException('Conversation not found', 404);
        }

        // Process attachments
        $attachmentsData = $this->processAttachments($attachments);

        // Process raw response
        $rawResponseData = $this->jsonEncode($raw_response);

        // Process sent context
        $sentContextData = $this->jsonEncode($sent_context);

        // Process request payload (for assistant messages, stores the API request for debugging)
        // Sanitize to remove large base64 image data before storing
        $sanitizedPayload = $this->sanitizePayloadForStorage($request_payload);
        $requestPayloadData = $this->jsonEncode($sanitizedPayload);

        $data = [
            'id_llmConversations' => $conversation_id,
            'role' => $role,
            'content' => $content,
            'attachments' => $attachmentsData,
            'model' => $model,
            'tokens_used' => $tokens_used,
            'prompt_tokens' => $prompt_tokens,
            'completion_tokens' => $completion_tokens,
            'raw_response' => $rawResponseData,
            'sent_context' => $sentContextData,
            'reasoning' => $reasoning,
            'is_validated' => $is_validated ? 1 : 0,
            'request_payload' => $requestPayloadData
        ];

        // Raw provider stream chunks in the content point to a streaming bug upstream.
        // Report it but keep the stored text intact: legitimate content (pasted JSON,
        // structured responses with `{"id":` form fields) must never be cut off.
        if (strpos($data['content'], '"chat.completion.chunk"') !== false) {
            $this->logError('Content field contains raw provider stream chunks');
        }

        $message_id = $this->db->insert('llmMessages', $data);

        // Update conversation timestamp
        $this->db->update_by_ids('llmConversations',
            ['updated_at' => date('Y-m-d H:i:s')],
            ['id' => $conversation_id]
        );

        // Clear cache
        $this->cacheManager->clearConversationMessageCache($conversation_id);

        // Log transaction
        $this->logTransaction(transactionTypes_insert, 'llmMessages', $message_id, $conversation['id_users'], "Message added to conversation $conversation_id");

        return $message_id;
    }

    /**
     * Log an assistant message from a normalized API response.
     *
     * This helper centralizes storage of:
     * - sent_context
     * - request_payload
     * - raw_response
     * - reasoning
     * - token usage (total + prompt/completion split when the provider reports it)
     *
     * @param int $conversation_id
     * @param string $content Assistant message content
     * @param string $model Model name
     * @param array|null $sent_context Context messages sent to the LLM
     * @param array|null $api_response Normalized response (content/usage/raw_response/reasoning/request_payload)
     * @param bool $is_validated Whether the message passed schema/format validation
     * @return int Message ID
     */
    public function addAssistantMessageFromApiResponse($conversation_id, $content, $model, $sent_context = null, $api_response = null, $is_validated = true)
    {
        $tokens_used = null;
        $prompt_tokens = null;
        $completion_tokens = null;
        $raw_response = null;
        $reasoning = null;
        $request_payload = null;

        if (is_array($api_response)) {
            $usage = (isset($api_response['usage']) && is_array($api_response['usage']))
                ? $api_response['usage']
                : array();
            if (array_key_exists('prompt_tokens', $usage)) {
                $prompt_tokens = (int)$usage['prompt_tokens'];
            }
            if (array_key_exists('completion_tokens', $usage)) {
                $completion_tokens = (int)$usage['completion_tokens'];
            }
            if (array_key_exists('total_tokens', $usage)) {
                $tokens_used = (int)$usage['total_tokens'];
            } elseif ($prompt_tokens !== null || $completion_tokens !== null) {
                $tokens_used = (int)$prompt_tokens + (int)$completion_tokens;
            }
            $raw_response = $api_response['raw_response'] ?? $api_response;
            $reasoning = $api_response['reasoning'] ?? null;
            $request_payload = $api_response['request_payload'] ?? null;
        }

        return $this->addMessage(
            $conversation_id,
            'assistant',
            $content,
            null,
            $model,
            $tokens_used,
            $raw_response,
            $sent_context,
            $reasoning,
            $is_validated,
            $request_payload,
            $prompt_tokens,
            $completion_tokens
        );
    }

    /**
     * Process attachments for storage
     * 
     * @param array|string|null $attachments Raw attachments data
     * @return string|null JSON encoded attachments
     */
    private function processAttachments($attachments)
    {
        if (!$attachments) {
            return null;
        }

        if (is_array($attachments)) {
            return $this->jsonEncode($attachments);
        }

        if (is_string($attachments)) {
            // Check if it's already valid JSON
            $decoded = json_decode($attachments, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $attachments;
            }
            
            // Backward compatibility - single path string
            return $this->jsonEncode([[
                'path' => $attachments,
                'original_name' => basename($attachments)
            ]]);
        }

        return null;
    }

    /**
     * Update a message
     *
     * @param int $message_id Message ID
     * @param array $data Data to update
     * @return bool Success
     */
    public function updateMessage($message_id, $data)
    {
        // A request trace rebuilds sent history from these columns: once a
        // trace references the row, what was sent must stay what is stored.
        // The lock is a condition of the UPDATE itself, so a trace recorded at
        // the same time cannot slip in between check and write, and a database
        // without the column (code deployed before v1.7.0.sql) fails the update.
        if (array_key_exists('content', $data) || array_key_exists('attachments', $data)) {
            $updated = $this->db->update_by_ids('llmMessages', $data, ['id' => $message_id, 'trace_locked' => 0]);
            if ($updated === 0) {
                $row = $this->db->query_db_first(
                    'SELECT trace_locked FROM llmMessages WHERE id = :id',
                    [':id' => (int)$message_id]
                );
                if (!empty($row['trace_locked'])) {
                    throw new LlmException('Message is referenced by a request trace', 409);
                }
            }
            return $updated;
        }
        return $this->db->update_by_ids('llmMessages', $data, ['id' => $message_id]);
    }

    /**
     * Get conversation messages (only validated messages for user-facing chat)
     * 
     * @param int $conversation_id Conversation ID
     * @param int $limit Maximum messages to return
     * @return array Array of validated messages
     */
    public function getConversationMessages($conversation_id, $limit = LLM_DEFAULT_MESSAGE_LIMIT)
    {
        $cached = $this->cacheManager->get(LLM_CACHE_CONVERSATION_MESSAGES, $conversation_id, ['limit' => $limit]);

        if ($cached !== false) {
            return $cached;
        }

        // Only return validated messages (is_validated = 1) for user-facing chat
        $messages = $this->db->query_db(
            "SELECT m.id, m.role, m.content, m.attachments, m.model, m.tokens_used, m.timestamp
             FROM llmMessages m
             INNER JOIN (
                 SELECT id FROM llmMessages
                 WHERE id_llmConversations = :conversation_id AND deleted = 0 AND is_validated = 1
                 ORDER BY timestamp DESC, id DESC
                 LIMIT " . (int)$limit . "
             ) recent ON m.id = recent.id
             ORDER BY m.timestamp ASC, m.id ASC;",
            [':conversation_id' => $conversation_id]
        );

        $this->cacheManager->set(LLM_CACHE_CONVERSATION_MESSAGES, $conversation_id, $messages, ['limit' => $limit]);
        return $messages;
    }

    /* =========================================================================
     * LLM API INTEGRATION
     * ========================================================================= */

    /**
     * Get available models from all configured LLM servers.
     *
     * Model IDs are returned in canonical scoped format:
     *   "ServerName :: model-id"
     * so server routing remains explicit at selection and execution time.
     *
     * @param array|null $config Optional configuration override
     * @return array Array of model data
     */
    public function getAvailableModels($config = null, $modelType = 'llm')
    {
        if (!$config) {
            $config = $this->getLlmConfig();
        }

        $servers = $config['llm_servers'] ?? [];
        $cacheParams = array(
            'modelType' => (string)$modelType,
            'v' => '2',
            'servers' => $this->buildModelsCacheFingerprint($servers, $config),
        );

        // CMS prop pages call this for llm_model and speech_to_text_model on
        // every render; cache avoids sequential OpenAI/GPUStack /models waits.
        return $this->cacheManager->remember(
            LLM_CACHE_AVAILABLE_MODELS,
            'list',
            function () use ($config, $servers, $modelType) {
                return $this->fetchAvailableModelsUncached($config, $servers, $modelType);
            },
            $cacheParams,
            LlmCacheManager::DEFAULT_TTL
        );
    }

    /**
     * Drop cached provider model lists (e.g. after API server settings change).
     *
     * @return void
     */
    public function clearAvailableModelsCache()
    {
        $this->cache->clear_cache(LLM_CACHE_AVAILABLE_MODELS);
    }

    /**
     * Fetch models from all configured servers without reading the models cache.
     *
     * @param array $config
     * @param array $servers
     * @param string $modelType
     * @return array
     */
    private function fetchAvailableModelsUncached($config, $servers, $modelType)
    {
        $listTimeout = $this->getModelsFetchTimeout($config);

        // Fallback: single-server legacy mode
        if (empty($servers)) {
            return $this->fetchModelsFromServer([
                'name' => 'Default',
                'base_url' => $config['llm_base_url'],
                'api_key' => $config['llm_api_key']
            ], $listTimeout, false, $modelType);
        }

        // Fetch all servers in parallel — sequential OpenAI+GPUStack waits
        // made CMS prop pages take multiple seconds on every load.
        $allModels = $this->fetchModelsFromServersParallel($servers, $listTimeout, true, $modelType);

        if (empty($allModels)) {
            return $this->getDefaultModelListByType($modelType);
        }

        return $allModels;
    }

    /**
     * Timeout used only for listing /models (CMS selects), capped for snappy admin UI.
     *
     * @param array $config
     * @return int
     */
    private function getModelsFetchTimeout($config)
    {
        $configured = isset($config['llm_timeout']) ? (int)$config['llm_timeout'] : LLM_DEFAULT_TIMEOUT;
        $cap = defined('LLM_MODELS_FETCH_TIMEOUT') ? (int)LLM_MODELS_FETCH_TIMEOUT : 5;
        if ($configured <= 0) {
            $configured = LLM_DEFAULT_TIMEOUT;
        }
        return max(1, min($configured, $cap));
    }

    /**
     * Fingerprint servers for the models cache key without storing secrets in the key text.
     *
     * @param array $servers
     * @param array $config
     * @return string
     */
    private function buildModelsCacheFingerprint($servers, $config)
    {
        $parts = array();
        if (!empty($servers)) {
            foreach ($servers as $server) {
                $parts[] = array(
                    'name' => (string)($server['name'] ?? ''),
                    'base_url' => (string)($server['base_url'] ?? ''),
                    'api_key_hash' => substr(hash('sha256', (string)($server['api_key'] ?? '')), 0, 12),
                );
            }
        } else {
            $parts[] = array(
                'name' => 'Default',
                'base_url' => (string)($config['llm_base_url'] ?? ''),
                'api_key_hash' => substr(hash('sha256', (string)($config['llm_api_key'] ?? '')), 0, 12),
            );
        }
        return md5(json_encode($parts));
    }

    /**
     * Public wrapper so hooks/components can normalize legacy raw model values
     * to canonical scoped IDs before rendering selects.
     *
     * @param string $model
     * @return string
     */
    public function normalizeModelIdentifier($model)
    {
        return $this->normalizeModelIdentifierForStorage($model);
    }

    /**
     * Fetch models from a single server endpoint.
     *
     * Uses a dedicated curl call with an explicit timeout. Core
     * BaseModel::execute_curl_call() ignores `$data['timeout']` and defaults
     * to 100s, which made CMS model dropdowns hang on slow providers.
     *
     * @param array $server Server config {name, base_url, api_key}
     * @param int $timeout Request timeout
     * @param bool $prefix Whether to prefix model ids with server name
     * @return array Normalized model list
     */
    private function fetchModelsFromServer($server, $timeout, $prefix = false, $modelType = 'llm')
    {
        $provider = $this->getProviderForServer($server);
        $url = $provider->getApiUrl($server['base_url'] ?? '', LLM_API_MODELS);
        $headers = $provider->getAuthHeaders($server['api_key'] ?? '');

        $response = $this->executeModelsListCurl($url, $headers, (int)$timeout);
        if (!$response || !is_array($response) || empty($response['data'])) {
            return [];
        }

        $models = $this->normalizeModels($response['data']);
        $models = $this->filterModelsByType($models, $modelType);

        if ($prefix && !empty($server['name'])) {
            foreach ($models as &$model) {
                $this->applyServerScopeToModel($model, $server['name'] ?? 'Default');
            }
            unset($model);
        }

        return $models;
    }

    /**
     * Prefix model id (and display name) with the server/provider entry name.
     *
     * React settings use `name || id` for the dropdown label; without scoping
     * `name`, Anthropic display_name values appear without "Anthropic :: ".
     *
     * @param array $model
     * @param string $serverName
     * @return void
     */
    private function applyServerScopeToModel(array &$model, $serverName)
    {
        $rawId = $model['id'] ?? '';
        $model['id'] = $this->buildScopedModelId($serverName, $rawId, true);
        if (!empty($model['name'])) {
            $model['name'] = $this->buildScopedModelId($serverName, $model['name'], true);
        } else {
            $model['name'] = $model['id'];
        }
    }

    /**
     * Fetch /models from multiple servers in parallel via curl_multi.
     *
     * @param array $servers
     * @param int $timeout
     * @param bool $prefix
     * @param string $modelType
     * @return array
     */
    private function fetchModelsFromServersParallel($servers, $timeout, $prefix, $modelType)
    {
        if (count($servers) <= 1) {
            $server = $servers[0] ?? null;
            return $server
                ? $this->fetchModelsFromServer($server, $timeout, $prefix, $modelType)
                : array();
        }

        $multi = curl_multi_init();
        $handles = array();

        foreach ($servers as $index => $server) {
            $provider = $this->getProviderForServer($server);
            $url = $provider->getApiUrl($server['base_url'] ?? '', LLM_API_MODELS);
            $headers = $provider->getAuthHeaders($server['api_key'] ?? '');
            $ch = curl_init();
            $opts = array(
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_TIMEOUT => max(1, (int)$timeout),
                CURLOPT_CONNECTTIMEOUT => max(1, min(3, (int)$timeout)),
                CURLOPT_HTTPHEADER => $headers,
            );
            if (defined('DEBUG') && DEBUG) {
                $opts[CURLOPT_SSL_VERIFYHOST] = false;
                $opts[CURLOPT_SSL_VERIFYPEER] = false;
            }
            curl_setopt_array($ch, $opts);
            curl_multi_add_handle($multi, $ch);
            $handles[$index] = $ch;
        }

        $running = null;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.5);
            }
        } while ($running && $status === CURLM_OK);

        $allModels = array();
        foreach ($handles as $index => $ch) {
            $raw = curl_multi_getcontent($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);

            if ($httpCode >= 400 || $raw === false || $raw === null || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || empty($decoded['data'])) {
                continue;
            }

            $server = $servers[$index];
            $models = $this->normalizeModels($decoded['data']);
            $models = $this->filterModelsByType($models, $modelType);
            if ($prefix && !empty($server['name'])) {
                foreach ($models as &$model) {
                    $this->applyServerScopeToModel($model, $server['name'] ?? 'Default');
                }
                unset($model);
            }
            $allModels = array_merge($allModels, $models);
        }

        curl_multi_close($multi);
        return $allModels;
    }

    /**
     * GET /models with an enforced timeout (unlike BaseModel::execute_curl_call).
     *
     * @param string $url
     * @param array $headers
     * @param int $timeout
     * @return array|null Decoded JSON or null on failure
     */
    private function executeModelsListCurl($url, $headers, $timeout)
    {
        $curl = curl_init();
        $opts = array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_TIMEOUT => max(1, (int)$timeout),
            CURLOPT_CONNECTTIMEOUT => max(1, min(3, (int)$timeout)),
            CURLOPT_HTTPHEADER => $headers,
        );
        if (defined('DEBUG') && DEBUG) {
            $opts[CURLOPT_SSL_VERIFYHOST] = false;
            $opts[CURLOPT_SSL_VERIFYPEER] = false;
        }
        curl_setopt_array($curl, $opts);
        $raw = curl_exec($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $errno = curl_errno($curl);
        curl_close($curl);

        if ($errno !== 0 || $raw === false || $httpCode >= 400) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Filter model list by usage type.
     *
     * For 'llm': excludes audio, embedding, and reranker models so users
     * only see chat-capable models.
     * For 'audio': includes only whisper/speech models.
     *
     * @param array $models
     * @param string $modelType Supported: llm, audio
     * @return array
     */
    private function filterModelsByType($models, $modelType)
    {
        if ($modelType === 'audio') {
            return array_values(array_filter($models, function ($model) {
                $id = strtolower($model['id'] ?? '');
                return $this->isAudioModelId($id);
            }));
        }

        // For 'llm' type: exclude non-chat models (audio, embedding, reranker)
        return array_values(array_filter($models, function ($model) {
            $id = $model['id'] ?? '';
            return !LlmModelCapabilities::isNonChatModel($id) && !$this->isAudioModelId(strtolower($id));
        }));
    }

    /**
     * Determine whether a model id is audio/speech-to-text capable.
     *
     * @param string $id
     * @return bool
     */
    private function isAudioModelId($id)
    {
        return strpos($id, 'whisper') !== false
            || strpos($id, 'speech') !== false
            || strpos($id, 'audio') !== false
            || strpos($id, 'tts') !== false;
    }

    /**
     * Normalize models from different providers
     * 
     * @param array $models Raw model data
     * @return array Normalized models
     */
    private function normalizeModels($models)
    {
        return array_map(function($model) {
            if (isset($model['info'])) {
                return [
                    'id' => $model['id'],
                    'created' => $model['created'] ?? time(),
                    'object' => $model['object'] ?? 'model',
                    'owned_by' => $model['owned_by'] ?? 'unknown',
                    'meta' => $model['info']['meta'] ?? null
                ];
            }

            // Anthropic Models API: display_name + created_at (RFC3339), no owned_by
            if (isset($model['display_name']) || isset($model['created_at'])) {
                $created = time();
                if (!empty($model['created_at'])) {
                    $ts = strtotime((string)$model['created_at']);
                    if ($ts !== false) {
                        $created = $ts;
                    }
                }
                return [
                    'id' => $model['id'] ?? '',
                    'name' => $model['display_name'] ?? ($model['id'] ?? ''),
                    'created' => $created,
                    'object' => $model['type'] ?? 'model',
                    'owned_by' => $model['owned_by'] ?? 'anthropic',
                    'meta' => isset($model['capabilities']) ? ['capabilities' => $model['capabilities']] : null,
                ];
            }

            return $model;
        }, $models);
    }

    /**
     * Get default model list when API is unavailable
     * 
     * @return array Default model list
     */
    private function getDefaultModelList()
    {
        return [
            "data" => [
                ["id" => "qwen3-coder-30b-a3b-instruct", "created" => 1764016765, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "gpt-oss-120b", "created" => 1763993286, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "apertus-8b-instruct-2509", "created" => 1764237775, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "deepseek-r1-0528-qwen3-8b", "created" => 1764223774, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "minimax-m2", "created" => 1764020415, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "internvl3-8b-instruct", "created" => 1764016711, "object" => "model", "owned_by" => "gpustack", "meta" => null],
                ["id" => "qwen3-vl-8b-instruct", "created" => 1764572225, "object" => "model", "owned_by" => "gpustack", "meta" => null]
            ],
            "object" => "list"
        ];
    }

    /**
     * Default fallback list by model type.
     *
     * @param string $modelType
     * @return array
     */
    private function getDefaultModelListByType($modelType)
    {
        if ($modelType === 'audio') {
            return [
                ['id' => 'faster-whisper-large-v3', 'name' => 'Faster Whisper Large V3'],
                ['id' => 'whisper-large-v3', 'name' => 'Whisper Large V3'],
                ['id' => 'whisper-medium', 'name' => 'Whisper Medium'],
                ['id' => 'whisper-small', 'name' => 'Whisper Small']
            ];
        }

        return $this->getDefaultModelList()['data'];
    }

    /**
     * Execute a curl call to the LLM API with detailed error handling
     * 
     * Unlike BaseModel::execute_curl_call, this method provides:
     * - Actual curl error messages
     * - HTTP status codes
     * - Raw response even on failure (for debugging)
     * - Proper timeout handling
     * 
     * @param string $url API endpoint URL
     * @param array $headers HTTP headers
     * @param array $payload Request payload
     * @param int $timeout Request timeout in seconds
     * @return array ['error' => bool, 'response' => mixed, 'http_code' => int, 'error_message' => string, 'raw_response' => string]
     */
    private function executeLlmCurlCall($url, $headers, $payload, $timeout = 120)
    {
        $curl = curl_init();
        
        $curl_options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => $headers
        ];
        
        // Skip SSL verification in debug mode (for local testing)
        if (defined('DEBUG') && DEBUG) {
            $curl_options[CURLOPT_SSL_VERIFYHOST] = false;
            $curl_options[CURLOPT_SSL_VERIFYPEER] = false;
        }
        
        curl_setopt_array($curl, $curl_options);
        
        $raw_response = curl_exec($curl);
        $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($curl);
        $curl_errno = curl_errno($curl);
        
        curl_close($curl);
        
        // Check for curl errors
        if ($curl_errno !== 0) {
            return [
                'error' => true,
                'response' => null,
                'http_code' => $http_code,
                'error_message' => "Curl error {$curl_errno}: {$curl_error}",
                'raw_response' => $raw_response
            ];
        }
        
        // Check for HTTP errors
        if ($http_code >= 400) {
            $apiDetail = $this->extractProviderErrorMessage($raw_response);
            return [
                'error' => true,
                'response' => null,
                'http_code' => $http_code,
                'error_message' => $apiDetail
                    ? "HTTP error {$http_code}: {$apiDetail}"
                    : "HTTP error {$http_code}",
                'raw_response' => $raw_response
            ];
        }
        
        // Try to decode JSON
        $decoded = json_decode($raw_response, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'error' => true,
                'response' => null,
                'http_code' => $http_code,
                'error_message' => "Invalid JSON response: " . json_last_error_msg(),
                'raw_response' => $raw_response
            ];
        }
        
        // Success
        return [
            'error' => false,
            'response' => $decoded,
            'http_code' => $http_code,
            'error_message' => null,
            'raw_response' => $raw_response
        ];
    }

    /**
     * Pull a human-readable error string from an OpenAI-compatible error body.
     *
     * @param string|null $raw_response
     * @return string|null
     */
    private function extractProviderErrorMessage($raw_response)
    {
        if ($raw_response === null || $raw_response === '') {
            return null;
        }

        $decoded = is_array($raw_response) ? $raw_response : json_decode($raw_response, true);
        if (!is_array($decoded)) {
            $trimmed = trim((string)$raw_response);
            return $trimmed !== '' ? substr($trimmed, 0, 500) : null;
        }

        if (!empty($decoded['error']['message']) && is_string($decoded['error']['message'])) {
            return $decoded['error']['message'];
        }
        if (!empty($decoded['error']) && is_string($decoded['error'])) {
            return $decoded['error'];
        }
        if (!empty($decoded['message']) && is_string($decoded['message'])) {
            return $decoded['message'];
        }

        return null;
    }

    /**
     * Log the assistant reply of a successful call together with its request
     * trace (doc/request-traces.md).
     *
     * The reply and its trace are written in one LlmTransaction (a savepoint
     * when the caller already has one open, so only this write is undone). The
     * reply is written with its full sent_context / request_payload first; they
     * are cleared only after the trace is stored and verified, and only when
     * the `llm_trace_store_blobs` setting is off. A message therefore always
     * has the blobs, a verified trace, or both. Tracing never fails the call:
     * record() rolls back its own part and reports a fallback instead.
     *
     * @param array $log_options callLlmApi() options; `trace_rows` = history rows the caller sent
     * @param string $content Assistant content to log
     * @param string $model
     * @param array|null $sent_context
     * @param array $normalized Normalized response incl. request_payload
     * @param bool $is_validated
     * @param array $messages Neutral messages passed to callLlmApi()
     * @param string $provider_id
     * @param array $payload Wire payload
     * @param array $config getLlmConfig()
     * @return int Message id
     */
    protected function logAssistantWithTrace($log_options, $content, $model, $sent_context, $normalized, $is_validated, $messages, $provider_id, $payload, $config)
    {
        require_once __DIR__ . '/trace/LlmRequestTraceService.php';
        require_once __DIR__ . '/LlmApiFormatterService.php';
        require_once __DIR__ . '/LlmModelCapabilities.php';
        require_once __DIR__ . '/LlmTransaction.php';

        $logged = $normalized;
        if (!array_key_exists('raw_response', $logged)) {
            // raw_response falls back to the whole response: keep the request out of it
            $raw = $normalized;
            unset($raw['request_payload']);
            $logged['raw_response'] = $raw;
        }
        LlmTransaction::begin($this->db);
        try {
            $message_id = $this->addAssistantMessageFromApiResponse(
                (int)$log_options['conversation_id'],
                $content,
                $model,
                $sent_context,
                $logged,
                $is_validated
            );

            // record() never throws; its setup must not either, or the
            // rollback below would also drop the reply
            try {
                $formatter = new LlmApiFormatterService($this->services, $model);
                $is_vision = LlmModelCapabilities::isVisionModel($model);
                $format_row = function ($row) use ($formatter, $is_vision) {
                    return $formatter->formatStoredMessage($row, $is_vision);
                };
                $trace = (new LlmRequestTraceService($this->db))->record(
                    $message_id,
                    (int)$log_options['conversation_id'],
                    (string)$provider_id,
                    LlmRequestTraceService::paramsOf(is_array($payload) ? $payload : array()),
                    is_array($messages) ? $messages : array(),
                    is_array($log_options['trace_rows'] ?? null) ? $log_options['trace_rows'] : array(),
                    $format_row,
                    $this->getPluginVersion(),
                    array($formatter, 'imageDataUrl')
                );
            } catch (\Throwable $e) {
                LlmErrorReporter::log('trace_fallback: preparing the request trace of message ' . (int)$message_id, $e);
                $trace = array('trace_id' => null, 'verified' => false, 'fallback' => 'exception');
            }

            if ($trace['verified'] && !LlmRequestTraceService::storeBlobsEnabled($config)) {
                $this->db->update_by_ids('llmMessages', array('sent_context' => null, 'request_payload' => null), array('id' => $message_id));
            }
            LlmTransaction::commit($this->db);
        } catch (\Throwable $e) {
            LlmTransaction::rollback($this->db);
            throw $e;
        }
        return $message_id;
    }

    /**
     * @return string Installed plugin version (plugins.version), '' when unknown
     */
    private function getPluginVersion()
    {
        static $version = null;
        if ($version === null) {
            $row = $this->db->query_db_first("SELECT version FROM plugins WHERE `name` = 'llm'");
            $version = (string)($row['version'] ?? '');
        }
        return $version;
    }

    /**
     * Call LLM API for chat completion
     *
     * Uses provider abstraction to handle different API formats.
     * 
     * @param array $messages Messages to send
     * @param string $model Model name
     * @param float|null $temperature Temperature setting
     * @param int|null $max_tokens Max tokens setting
     * @param array $log_options Required logging options (strict mode):
     *   - conversation_id (int, required)
     *   - sent_context (array|null, context to persist with assistant message)
     *   - is_validated (bool, default true)
     *   - assistant_content (string|null, optional override for logged content)
     *   - reasoning_effort (string|null, optional: none|minimal|low|medium|high|xhigh|max)
     *   - trace_rows (array, optional: the llmMessages rows sent as history; the
     *     request trace references them instead of storing their text)
     * @return array Normalized response with 'request_payload' containing the full API request
     * @throws LlmApiException If API call fails
     * @throws InvalidArgumentException If strict logging options are missing
     */
    public function callLlmApi($messages, $model, $temperature = null, $max_tokens = null, $log_options = null)
    {
        if (!is_array($log_options) || empty($log_options['conversation_id'])) {
            throw new InvalidArgumentException(
                'callLlmApi strict mode requires log_options with conversation_id'
            );
        }

        // Every request sends one system message at the start (v1.12.0):
        // forms, chat, interview, scripts, memory, Prompt Lab, therapy chat.
        // Payload, logged request and request trace all use the merged list.
        $messages = LlmSystemMessages::merge(is_array($messages) ? $messages : array());

        $config = $this->getLlmConfig();

        // Resolve server from model identifier (handles "ServerName :: model" prefix)
        $resolved = $this->resolveModelServer($model);
        $server = $resolved['server'];
        $rawModel = $resolved['model'];

        // Use the provider for the resolved server
        $provider = $this->getProviderForServer($server);

        // Get API URL using provider
        $url = $provider->getApiUrl($server['base_url'], LLM_API_CHAT_COMPLETIONS);

        // Validate parameters using validator
        require_once __DIR__ . '/LlmModelCapabilities.php';
        $temp_value = LlmValidator::temperature($temperature, $config['llm_temperature']);
        $max_tokens_value = LlmValidator::maxTokens($max_tokens, $config['llm_max_tokens']);
        $reasoning_effort = LlmModelCapabilities::normalizeReasoningEffort(
            $log_options['reasoning_effort'] ?? ($config['llm_reasoning_effort'] ?? null),
            $this->db
        );

        // Convert messages for model compatibility (handles system role support).
        // Anthropic (and similar) keep role=system so the provider can lift it
        // into a top-level `system` field — do not flatten by model-name heuristics.
        if ($provider->usesTopLevelSystemPrompt()) {
            $converted_messages = $messages;
        } else {
            $converted_messages = LlmModelCapabilities::convertMessagesForModel($messages, $rawModel);
        }

        // Build standard payload
        $payload = [
            'model' => $rawModel,
            'messages' => $converted_messages,
            'temperature' => $temp_value,
            'max_tokens' => $max_tokens_value,
            'stream' => false
        ];
        if ($reasoning_effort !== null) {
            // Internal key — providers map or strip in adaptChatCompletionPayload()
            $payload['reasoning_effort'] = $reasoning_effort;
        }
        // Merge provider-specific parameters, then let the provider adapt the
        // full payload (OpenAI → max_completion_tokens; GPUStack keeps max_tokens).
        $providerParams = $provider->getAdditionalRequestParams($payload);
        $payload = array_merge($payload, $providerParams);
        $payload = $provider->adaptChatCompletionPayload($payload);

        // Get authentication headers from provider
        $headers = $provider->getAuthHeaders($server['api_key']);

        // Make API request with detailed error handling
        $curl_result = $this->executeLlmCurlCall($url, $headers, $payload, $config['llm_timeout']);
        
        if ($curl_result['error']) {
            $error_msg = $curl_result['error_message'] ?? 'Unknown curl error';
            $http_code = $curl_result['http_code'] ?? 0;
            $raw_response = $curl_result['raw_response'] ?? null;
            
            // Log detailed error for debugging
            $this->logWarning('LLM API curl failed', [
                'error' => $error_msg,
                'http_code' => $http_code,
                'url' => $url,
                'raw_response_preview' => $raw_response ? substr($raw_response, 0, 500) : null
            ]);

            try {
                $this->addMessage(
                    (int)$log_options['conversation_id'],
                    'assistant',
                    '[API ERROR] ' . $error_msg,
                    null,
                    $model,
                    null,
                    ['error' => $error_msg, 'http_code' => $http_code, 'raw_response' => $raw_response],
                    $log_options['sent_context'] ?? null,
                    null,
                    false,
                    $payload
                );
            } catch (Exception $logException) {
                LlmErrorReporter::log('LLM API error auto-log', $logException);
            }
            
            if ($http_code >= 400) {
                throw LlmApiException::httpError($http_code, $raw_response, $payload);
            }
            throw LlmApiException::connectionFailed($url, $error_msg, $payload);
        }
        
        $response = $curl_result['response'];

        // If response is a string, try to decode it as JSON
        if (is_string($response)) {
            $decoded = json_decode($response, true);
            if ($decoded !== null) {
                $response = $decoded;
            } else {
            $this->logWarning('LLM API returned raw string', ['response' => substr($response, 0, 500)]);
            throw LlmApiException::invalidResponse('Unexpected string response', $response);
            }
        }

        // Normalize response using resolved provider
        try {
            $normalized = $provider->normalizeResponse($response);
            // Include the full request payload in the response for debugging
            $normalized['request_payload'] = $payload;

            // Optional centralized assistant-message logging for consistency.
            $assistant_content = $log_options['assistant_content'] ?? ($normalized['content'] ?? null);
            if (!is_string($assistant_content) || trim($assistant_content) === '') {
                $assistant_content = '(empty response)';
            }
            $sent_context = $log_options['sent_context'] ?? null;
            $is_validated = array_key_exists('is_validated', $log_options)
                ? (bool)$log_options['is_validated']
                : true;

            try {
                $logged_message_id = $this->logAssistantWithTrace(
                    $log_options,
                    trim((string)$assistant_content),
                    $model,
                    $sent_context,
                    $normalized,
                    $is_validated,
                    $messages,
                    $provider->getProviderId(),
                    $payload,
                    $config
                );
                $normalized['logged_message_id'] = $logged_message_id;
            } catch (Exception $logException) {
                LlmErrorReporter::log('LLM API auto-log', $logException, $log_options['conversation_id']);
            }

            return $normalized;
        } catch (Exception $e) {
            try {
                $this->addMessage(
                    (int)$log_options['conversation_id'],
                    'assistant',
                    '[API ERROR] Provider normalization failed: ' . $e->getMessage(),
                    null,
                    $model,
                    null,
                    ['error' => $e->getMessage(), 'raw_response' => $response],
                    $log_options['sent_context'] ?? null,
                    null,
                    false,
                    $payload
                );
            } catch (Exception $logException) {
                LlmErrorReporter::log('LLM API normalization auto-log', $logException);
            }
            LlmErrorReporter::log('Provider normalization', $e);
            throw LlmApiException::normalizationFailed($provider->getProviderName(), $e->getMessage(), $response, $payload);
        }
    }
}
?>
