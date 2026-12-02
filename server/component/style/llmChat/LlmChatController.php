<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */
?>
<?php
require_once __DIR__ . "/../../../../../../component/BaseController.php";
require_once __DIR__ . "/../../LlmJsonResponseTrait.php";
require_once __DIR__ . "/../../../service/LlmService.php";
require_once __DIR__ . "/../../../service/LlmCsrfService.php";
require_once __DIR__ . "/../../../service/LlmErrorReporter.php";
require_once __DIR__ . "/../../../service/LlmFileUploadService.php";
require_once __DIR__ . "/../../../service/LlmApiFormatterService.php";
require_once __DIR__ . "/../../../service/LlmStrictConversationService.php";
require_once __DIR__ . "/../../../service/LlmFormModeService.php";
require_once __DIR__ . "/../../../service/LlmFloatingModeService.php";
require_once __DIR__ . "/../../../service/LlmDataSavingService.php";
require_once __DIR__ . "/../../../service/LlmContextService.php";
require_once __DIR__ . "/../../../service/LlmProgressTrackingService.php";
require_once __DIR__ . "/../../../service/LlmResponseService.php";
require_once __DIR__ . "/../../../service/LlmDangerDetectionService.php";
require_once __DIR__ . "/../../../service/LlmSpeechToTextService.php";
/**
 * LLM Chat Controller
 * 
 * Handles API requests for the LLM chat component.
 * 
 * IMPORTANT: Section ID Validation
 * ================================
 * Every request (GET/POST) must include section_id parameter.
 * The controller validates that the requested section_id matches
 * this model's section_id before processing. This ensures that
 * when multiple llmChat instances exist on the same page, each
 * controller only handles requests meant for its section.
 * 
 * Request Flow:
 * 1. Constructor checks if section_id matches this model
 * 2. If no match, constructor returns early (another controller will handle)
 * 3. If match, initialize services and process the request
 * 
 * @author SelfHelp Team
 */
class LlmChatController extends BaseController
{
    use LlmJsonResponseTrait;
    /** @var LlmService Core LLM service */
    private $llm_service;

    /** @var LlmContextService Context building service */
    private $context_service;

    /** @var LlmFileUploadService File upload service */
    private $file_upload_service;


    /** @var LlmFormModeService Form mode service */
    private $form_mode_service;

    /** @var LlmDataSavingService Data saving service */
    private $data_saving_service;

    /** @var LlmProgressTrackingService Progress tracking service */
    private $progress_tracking_service;

    /** @var LlmDangerDetectionService Danger detection service */
    private $danger_detection_service;

    /** @var LlmResponseService Unified response parsing and validation */
    private $response_service;

    /** @var LlmSpeechToTextService Speech-to-text transcription service */
    private $speech_service;

    /** @var float Request start time for activity logging */
    private $request_start_time;

    /** @var string|null Current API action being processed */
    private $current_action;

    /* Constructors ***********************************************************/

    /**
     * Constructor
     * 
     * Validates section_id and routes requests to appropriate handlers.
     * 
     * @param object $model The model instance
     */
    public function __construct($model)
    {
        parent::__construct($model);

        // CRITICAL: Validate section_id FIRST
        // This ensures only the correct controller handles the request
        // `current_keyword` is filled lazily, so it must be resolved through the getter; reading the
        // bare property returned null and let CMS saves (admin/cms_update/...) reach handleRequest().
        if (!$this->isRequestForThisSection() || $model->get_services()->get_router()->get_keyword_from_url() == 'admin') {
            return; // Another controller will handle this request
        }

        // Track request timing for activity logging
        $this->request_start_time = microtime(true);
        $this->current_action = null;

        // Initialize services
        $this->initializeServices();

        // Handle data requests (special case - early return)
        $router = $model->get_services()->get_router();
        if (is_array($router->route['params']) && isset($router->route['params']['data'])) {
            $model->return_data($router->route['params']['data']);
            return;
        }

        // Route the request
        $this->handleRequest();
    }

    /**
     * Check if the incoming request is meant for this section
     * 
     * Every API request must include section_id. This method validates
     * that the requested section matches this controller's model section.
     * 
     * @return bool True if request should be handled by this controller
     */
    private function isRequestForThisSection()
    {
        $requested_section_id = $_GET['section_id'] ?? $_POST['section_id'] ?? null;
        $model_section_id = $this->model->getSectionId();

        // For regular page loads (no section_id param), check if model section matches
        if ($requested_section_id === null) {
            // Allow regular page loads - no API action
            $action = $_GET['action'] ?? $_POST['action'] ?? null;

            // If no action, this is a page load - allow it
            if ($action === null) {
                return true;
            }

            // API request without section_id - reject
            return false;
        }

        // Validate section_id matches
        return (int) $requested_section_id === (int) $model_section_id;
    }

    /**
     * Initialize all required services
     */
    private function initializeServices()
    {
        $services = $this->model->get_services();

        // Core services
        $this->llm_service = new LlmService($services);
        $this->file_upload_service = new LlmFileUploadService($this->llm_service);
        $this->form_mode_service = new LlmFormModeService();
        $this->data_saving_service = new LlmDataSavingService($services);

        // Context services
        $floating_mode_service = new LlmFloatingModeService();
        $strict_conversation_service = new LlmStrictConversationService($this->llm_service);
        $api_formatter_service = new LlmApiFormatterService($services);


        // Progress tracking service - created before context service so it can be injected
        $this->progress_tracking_service = new LlmProgressTrackingService($services);

        // Danger detection service - handles notifications when LLM detects danger
        // Safety detection is performed by LLM via structured response schema
        $this->danger_detection_service = new LlmDangerDetectionService($services, $this->model);

        // Response service - unified response parsing and validation
        $this->response_service = new LlmResponseService($this->model, $services);

        // Composite services
        $this->context_service = new LlmContextService(
            $this->model,
            $this->form_mode_service,
            $floating_mode_service,
            $strict_conversation_service,
            $api_formatter_service,
            $this->progress_tracking_service,  // Pass progress tracking service for context building
            $services
        );

        // Speech-to-text service (standalone, separate from LLM chat)
        $this->speech_service = new LlmSpeechToTextService($services);
    }

    /**
     * Route incoming request to appropriate handler
     */
    private function handleRequest()
    {
        // Check if this is a mobile rendering request (no action, just structure)
        if (isset($_POST['mobile']) && $_POST['mobile'] && !isset($_POST['action']) && !isset($_GET['action'])) {
            // This is a mobile request for component structure, not an action
            // Skip request handling and let the view render normally
            return;
        }

        // Handle POST requests
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // Only POSTs that explicitly address the chat API are ours (an `action`, or the legacy bare
            // `message`). Anything else - a CMS save, another form on the same page - must pass through
            // untouched instead of being answered as an empty chat message.
            $action = $_POST['action'] ?? (isset($_POST['message']) ? 'send_message' : null);
            if ($action === null) {
                return;
            }
            $this->current_action = $action;
            $this->handlePostRequest($action);
            return;
        }

        // Handle GET requests
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $action = $_GET['action'] ?? null;
            $this->current_action = $action;
            $this->handleGetRequest($action);
            return;
        }
    }

    /**
     * Answer a request another website made on the participant's behalf with
     * a 403 (see LlmCsrfService::verifyRequestOrTrustedClient for what passes).
     *
     * @return bool True when the request was refused
     */
    private function rejectCrossSiteRequest()
    {
        if (LlmCsrfService::verifyRequestOrTrustedClient()) {
            return false;
        }
        $this->sendJsonResponse(['error' => 'Security check failed. Please reload the page and try again.'], 403);
        return true;
    }

    /**
     * Handle POST requests
     * 
     * @param string $action The action to perform
     */
    private function handlePostRequest($action)
    {
        if ($this->rejectCrossSiteRequest()) {
            return;
        }

        switch ($action) {
            case 'send_message':
                $this->handleSendMessage();
                break;
            case 'submit_form':
                $this->handleFormSubmission();
                break;
            case 'continue_conversation':
                $this->handleContinueConversation();
                break;
            case 'new_conversation':
                $this->handleNewConversation();
                break;
            case 'delete_conversation':
                $this->handleDeleteConversation();
                break;
            case 'confirm_topic':
                $this->handleConfirmTopic();
                break;
            case 'speech_transcribe':
                $this->handleSpeechTranscribe();
                break;
            default:
                // Legacy: handle direct message POST
                if (isset($_POST['message'])) {
                    $this->handleSendMessage();
                }
                break;
        }
    }

    /**
     * Handle GET requests
     *
     * @param string|null $action The action to perform
     */
    private function handleGetRequest($action)
    {
        switch ($action) {
            case 'get_config':
                $this->handleGetConfig();
                break;
            case 'get_conversation':
                $this->handleGetConversation();
                break;
            case 'get_conversations':
                $this->handleGetConversations();
                break;
            case 'get_auto_started':
                $this->handleGetAutoStarted();
                break;
            case 'start_auto_conversation':
                // The only GET that changes data (it creates a conversation)
                if (!$this->rejectCrossSiteRequest()) {
                    $this->handleStartAutoConversation();
                }
                break;
            case 'get_progress':
                $this->handleGetProgress();
                break;
            case 'debug_progress':
                $this->handleDebugProgress();
                break;
            default:
                // Regular page load - no auto-start logic here anymore
                // Auto-start is now handled client-side after page load
                break;
        }
    }

    /* Message Handling *******************************************************/

    /**
     * Resolve chat conversation from section CMS model (never from the client).
     * Open threads whose stored model no longer matches start a new conversation.
     *
     * @param int $user_id
     * @param int|string|null $conversation_id
     * @param string|null $title_hint Text to use for auto-titling new conversations
     * @return array ['conversation_id' => int, 'is_new' => bool]
     * @throws Exception on rate limit or DB errors
     */
    private function resolveConversationWithRateLimit($user_id, $conversation_id, $title_hint = null)
    {
        $section_id = $this->model->getSectionId();
        $rate_data = $this->llm_service->checkRateLimit($user_id);

        $conv_result = $this->llm_service->resolveConversation(
            $user_id,
            $conversation_id,
            $rate_data,
            $this->model->getConfiguredModel(),
            $this->model->getLlmTemperature(),
            $this->model->getLlmMaxTokens(),
            $section_id
        );

        if ($conv_result['is_new'] && $title_hint) {
            $this->llm_service->updateNewConversationTitle($conv_result['conversation_id'], $user_id, $title_hint);
        }

        $this->llm_service->updateRateLimit($user_id, $rate_data, $conv_result['conversation_id']);

        return $conv_result;
    }

    /**
     * Handle send message request
     */
    private function handleSendMessage()
    {
        $user_id = $this->validateUserOrFail();

        $message = trim($_POST['message'] ?? '');
        if (empty($message)) {
            $this->sendJsonResponse(['error' => 'Message cannot be empty'], 400);
            return;
        }

        $conversation_id = $_POST['conversation_id'] ?? null;
        $section_id = $this->model->getSectionId();

        if ($this->guardConversationBlocked($conversation_id)) {
            return;
        }

        try {
            $conv = $this->resolveConversationWithRateLimit($user_id, $conversation_id, $message);
            $conversation_id = $conv['conversation_id'];

            // Keyword pre-scan before storing the user message or calling the LLM.
            $danger_check = $this->danger_detection_service->checkMessage(
                $message,
                $user_id,
                $conversation_id
            );
            if (empty($danger_check['safe'])) {
                $this->sendJsonResponse([
                    'blocked' => true,
                    'type' => 'danger_detected',
                    'message' => $danger_check['message'] ?? $this->danger_detection_service->getBlockedMessage(),
                    'detected_keywords' => $danger_check['detected_keywords'] ?? [],
                    'conversation_id' => $conversation_id,
                ]);
                return;
            }

            // Guests share one account (and one upload folder), so they cannot attach files
            $uploaded_files = $this->llm_service->isGuestUser($user_id)
                ? null
                : $this->file_upload_service->handleFileUploads($user_id, $section_id, $conversation_id);

            $message_id = $this->llm_service->addMessage(
                $conversation_id,
                'user',
                $message,
                $uploaded_files,
                $this->model->getConfiguredModel()
            );

            if ($uploaded_files && $message_id) {
                $this->file_upload_service->updateFileNamesWithMessageId($user_id, $section_id, $conversation_id, $message_id, $uploaded_files);
            }

            // A typed message also runs the section's memory rules (v1.12.0)
            $this->sendLlmRequestAndRespond($conversation_id, $conv['is_new'], $message);

        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle form submission
     */
    private function handleFormSubmission()
    {
        $user_id = $this->validateUserOrFail();

        $form_values_json = $_POST['form_values'] ?? '{}';
        $readable_text = trim($_POST['readable_text'] ?? '');
        $conversation_id = $_POST['conversation_id'] ?? null;
        $section_id = $this->model->getSectionId();

        if ($this->guardConversationBlocked($conversation_id)) {
            return;
        }

        $form_values = $this->form_mode_service->parseFormValues($form_values_json);
        if ($form_values === null) {
            $this->sendJsonResponse(['error' => 'Invalid form values'], 400);
            return;
        }

        if (!$this->form_mode_service->hasSelections($form_values)) {
            $this->sendJsonResponse(['error' => 'Please select at least one option before submitting'], 400);
            return;
        }

        if (empty($readable_text)) {
            $readable_text = $this->form_mode_service->generateReadableTextFromFormValues($form_values);
        }

        if (empty($readable_text)) {
            $this->sendJsonResponse(['error' => 'Could not generate form submission text'], 400);
            return;
        }

        try {
            $conv = $this->resolveConversationWithRateLimit($user_id, $conversation_id, $readable_text);
            $conversation_id = $conv['conversation_id'];

            $danger_check = $this->danger_detection_service->checkMessage(
                $readable_text,
                $user_id,
                $conversation_id
            );
            if (empty($danger_check['safe'])) {
                $this->sendJsonResponse([
                    'blocked' => true,
                    'type' => 'danger_detected',
                    'message' => $danger_check['message'] ?? $this->danger_detection_service->getBlockedMessage(),
                    'detected_keywords' => $danger_check['detected_keywords'] ?? [],
                    'conversation_id' => $conversation_id,
                ]);
                return;
            }

            $form_metadata = $this->form_mode_service->createFormMetadata($form_values);
            $message_id = $this->llm_service->addMessage(
                $conversation_id,
                'user',
                $readable_text,
                $form_metadata,
                $this->model->getConfiguredModel()
            );

            // Saved records and memories are keyed by user id; every guest shares one,
            // so guest answers stay in the guest's own conversation only.
            if (!$this->llm_service->isGuestUser($user_id)) {
                if ($this->model->isDataSavingEnabled()) {
                    $this->saveFormDataToUserInput($form_values, $user_id, $message_id, $conversation_id);
                } else {
                    // Direct memory dispatch is a fallback only when the canonical
                    // UserInput/form-action pipeline is unavailable.
                    $this->dispatchMemoryUpdateIfEnabled($form_values, $readable_text, $user_id, $section_id, $conversation_id, $message_id);
                }
            }

            if ($this->model->isProgressTrackingEnabled()) {
                $this->handleTopicConfirmationIfApplicable($form_values, $conversation_id, $section_id);
            }

            $this->sendLlmRequestAndRespond($conversation_id, $conv['is_new']);

        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle continue conversation (for form mode when no form is present)
     */
    private function handleContinueConversation()
    {
        $user_id = $this->validateUserOrFail();

        $conversation_id = $_POST['conversation_id'] ?? null;
        $section_id = $this->model->getSectionId();

        if (!$conversation_id) {
            $this->sendJsonResponse(['error' => 'Conversation ID required'], 400);
            return;
        }

        try {
            $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
            if (!$conversation) {
                $this->sendJsonResponse(['error' => 'Conversation not found'], 404);
                return;
            }

            if ($this->guardConversationBlocked($conversation_id)) {
                return;
            }

            $rate_data = $this->llm_service->checkRateLimit($user_id);

            $this->llm_service->addMessage(
                $conversation_id,
                'user',
                "Please continue with the next step or form.",
                null,
                $this->model->getConfiguredModel()
            );

            $this->llm_service->updateRateLimit($user_id, $rate_data, $conversation_id);

            $this->sendLlmRequestAndRespond($conversation_id, false);

        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Send request to LLM and respond
     * 
     * Saves ALL LLM response attempts (including failed validation attempts) to the database.
     * Failed attempts are marked with is_validated=0 and are only visible in admin mode.
     * 
     * @param int $conversation_id The conversation ID
     * @param bool $is_new_conversation Whether this is a new conversation
     * @param string|null $memory_user_message The participant's typed message: once it is
     *  answered, the section's memory rules run in the background (form submissions and
     *  "continue" have their own trigger or none)
     */
    private function sendLlmRequestAndRespond($conversation_id, $is_new_conversation, $memory_user_message = null)
    {
        // Single choke point for every model call: a blocked conversation never reaches the LLM
        if ($this->guardConversationBlocked($conversation_id)) {
            return;
        }

        // Get messages and build API request
        $messages = $this->llm_service->getConversationMessages($conversation_id, 50);
        if (empty($messages)) {
            $this->sendJsonResponse(['error' => 'No messages found in conversation'], 400);
            return;
        }

        // Use the conversation's stored model (written from section config on create).
        $user_id = $_SESSION['id_user'] ?? null;
        $section_id = $this->model->getSectionId();
        $conversation = $user_id
            ? $this->llm_service->getConversation($conversation_id, $user_id, $section_id)
            : null;
        $model = !empty($conversation['model'])
            ? $conversation['model']
            : $this->model->getConfiguredModel();

        // Build API messages with progress tracking context if enabled
        $api_messages = $this->context_service->buildApiMessages($messages, $conversation_id, $section_id);
        if (empty($api_messages)) {
            $this->sendJsonResponse(['error' => 'No valid messages to send'], 400);
            return;
        }

        $context_messages = $this->context_service->getContextForTracking();
        $history_rows = $messages;

        // Call API with schema validation and retry logic
        $llm_callable = function ($messages) use ($conversation_id, $context_messages, $model, $history_rows) {
            return $this->llm_service->callLlmApi(
                $messages,
                $model,
                $this->model->getLlmTemperature(),
                $this->model->getLlmMaxTokens(),
                [
                    'conversation_id' => $conversation_id,
                    'sent_context' => $context_messages,
                    // mark false initially; final validated attempt is updated below
                    'is_validated' => false,
                    'reasoning_effort' => $this->model->getLlmReasoningEffort(),
                    // the request trace references these rows instead of copying them
                    'trace_rows' => $history_rows,
                ]
            );
        };

        $result = $this->response_service->callLlmWithSchemaValidation($llm_callable, $api_messages);
        $parsed = $result['response'];
        $response = $result['raw_response'];
        $response_data = $this->buildLlmResponseData(
            $parsed,
            $response,
            $result,
            $conversation_id,
            $is_new_conversation,
            $messages,
            $api_messages,
            $context_messages
        );

        if ($memory_user_message !== null && $result['valid'] && isset($parsed['data'])) {
            $this->scheduleChatMessageMemory(
                $memory_user_message,
                $this->response_service->toMarkdown($parsed['data']),
                $conversation_id,
                $response['logged_message_id'] ?? ($result['raw_response']['logged_message_id'] ?? null)
            );
        }

        $this->sendJsonResponse($response_data);
    }

    /**
     * Build the response data array from LLM result
     *
     * @param array $parsed Parsed response from schema validation
     * @param array|null $response Raw API response
     * @param array $result Full result from callLlmWithSchemaValidation
     * @param int $conversation_id Conversation ID
     * @param bool $is_new_conversation Whether this is a new conversation
     * @param array $messages Conversation messages
     * @param array $api_messages API messages sent to LLM
     * @param array $context_messages Context messages for tracking
     * @return array Response data for JSON response
     */
    private function buildLlmResponseData($parsed, $response, $result, $conversation_id, $is_new_conversation, $messages, $api_messages, $context_messages)
    {
        if ($response && isset($response['content'])) {
            $assistant_message = $response['content'];
            $tokens_used = $response['usage']['total_tokens'] ?? null;
            $reasoning = $response['reasoning'] ?? null;
            $raw_response = $response['raw_response'] ?? $response;
        } else {
            $fallback_data = $parsed['data'] ?? $parsed;
            $assistant_message = $this->extractMessageFromFallback($fallback_data);
            $tokens_used = null;
            $reasoning = null;
            $raw_response = ['error' => $result['error'] ?? 'LLM API request failed'];
        }
        $request_payload = $result['request_payload'] ?? $api_messages;

        if ($parsed['valid'] && isset($parsed['data'])) {
            $user_id = $this->model->getUserId();
            $this->handleSafetyDetection($parsed['data'], $conversation_id, $user_id);
        }

        $logged_message_id = $response['logged_message_id']
            ?? ($result['raw_response']['logged_message_id'] ?? null);
        if ($logged_message_id) {
            $this->llm_service->updateMessage($logged_message_id, [
                'is_validated' => $result['valid'] ? 1 : 0
            ]);
        }

        $response_data = [
            'conversation_id' => $conversation_id,
            'message' => $assistant_message,
            'is_new_conversation' => $is_new_conversation
        ];

        // Without a validated reply the message list shows nothing new, so the
        // participant gets only a fixed notice: the answer carries neither the raw
        // reply nor the technical reason (no `structured` block either). Both stay
        // in the unvalidated log row (admin console only).
        if (!$result['valid']) {
            $notice = LlmErrorReporter::userMessage($this->model->get_services()->get_db());
            $response_data['message'] = $notice;
            $response_data['notice'] = $notice;
        }

        if ($parsed['valid'] && isset($parsed['data'])) {
            if ($result['valid']) {
                $response_data['structured'] = $parsed['data'];
            }
            // A danger flag the model really produced is kept even on a failed turn
            $safety = $this->response_service->assessSafety($parsed['data']);
            if ($safety['is_safe'] === false || $safety['danger_level'] !== null) {
                $response_data['safety'] = $safety;
            }
        }

        if ($this->model->isProgressTrackingEnabled()) {
            $response_data['progress'] = $this->calculateConversationProgress($conversation_id, $messages);
        }

        return $response_data;
    }

    /**
     * Delegate safety detection to the danger detection service
     */
    private function handleSafetyDetection($parsed_response, $conversation_id, $user_id)
    {
        $this->danger_detection_service->processSafetyDetection(
            $this->response_service,
            $parsed_response,
            $conversation_id,
            $user_id,
            $this->model->getSectionId()
        );
    }

    /* Conversation Management ************************************************/

    /**
     * Handle new conversation creation
     */
    private function handleNewConversation()
    {
        $user_id = $this->validateUserOrFail();

        if (!$this->model->isConversationsListEnabled()) {
            $this->sendJsonResponse(['error' => 'Creating new conversations is not allowed when conversations list is disabled'], 403);
            return;
        }

        $title = trim($_POST['title'] ?? 'New Conversation');
        $section_id = $this->model->getSectionId();

        try {
            $rate_data = $this->llm_service->checkRateLimit($user_id);
            $conversation_id = $this->llm_service->createConversation(
                $user_id,
                $title,
                $this->model->getConfiguredModel(),
                null,
                null,
                $section_id
            );
            $this->llm_service->updateRateLimit($user_id, $rate_data, $conversation_id);

            $this->sendJsonResponse(['conversation_id' => $conversation_id]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle conversation deletion
     */
    private function handleDeleteConversation()
    {
        $user_id = $this->validateUserOrFail();

        $conversation_id = $_POST['conversation_id'] ?? null;
        if (!$conversation_id) {
            $this->sendJsonResponse(['error' => 'Conversation ID required'], 400);
            return;
        }

        try {
            $this->llm_service->deleteConversation($conversation_id, $user_id, $this->model->getSectionId());
            $this->sendJsonResponse(['success' => true]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle confirm topic request
     * 
     * Marks a topic as confirmed/understood by the user.
     * This is part of the confirmation-based progress tracking system.
     */
    private function handleConfirmTopic()
    {
        $user_id = $this->validateUserOrFail();

        $conversation_id = $_POST['conversation_id'] ?? null;
        $topic_id = $_POST['topic_id'] ?? null;

        if (!$conversation_id) {
            $this->sendJsonResponse(['error' => 'Conversation ID required'], 400);
            return;
        }

        if (!$topic_id) {
            $this->sendJsonResponse(['error' => 'Topic ID required'], 400);
            return;
        }

        try {
            $section_id = $this->model->getSectionId();

            // Verify user owns this conversation
            $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
            if (!$conversation) {
                $this->sendJsonResponse(['error' => 'Conversation not found'], 404);
                return;
            }

            // Get all topics from context for proper percentage calculation
            $context = $this->model->getConversationContext();
            $all_topics = $this->progress_tracking_service->extractTopicsFromContext($context);

            // Confirm the topic
            $success = $this->progress_tracking_service->confirmTopic($conversation_id, $section_id, $topic_id, $all_topics);

            if ($success) {
                // Return updated progress
                $messages = $this->llm_service->getConversationMessages($conversation_id, 50);
                $progress = $this->calculateConversationProgress($conversation_id, $messages);

                $this->sendJsonResponse([
                    'success' => true,
                    'topic_id' => $topic_id,
                    'progress' => $progress
                ]);
            } else {
                $this->sendJsonResponse(['error' => 'Failed to confirm topic'], 500);
            }
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /* GET Request Handlers ***************************************************/

    /**
     * Handle get config request
     */
    private function handleGetConfig()
    {
        $user_id = $this->validateUserOrFail();

        try {
            $config = $this->model->getChatConfig();
            $this->sendJsonResponse(['config' => $config]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle get conversation request
     */
    private function handleGetConversation()
    {
        $user_id = $this->validateUserOrFail();

        $conversation_id = $_GET['conversation_id'] ?? null;
        if (!$conversation_id) {
            $this->sendJsonResponse(['error' => 'Conversation ID required'], 400);
            return;
        }

        $section_id = $this->model->getSectionId();

        try {
            $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
            if (!$conversation) {
                $this->sendJsonResponse(['error' => 'Conversation not found'], 404);
                return;
            }

            $messages = $this->llm_service->getConversationMessages($conversation_id) ?: [];

            $response = [
                'conversation' => $conversation,
                'messages' => $messages
            ];

            // Include progress data if progress tracking is enabled
            if ($this->model->isProgressTrackingEnabled()) {
                $response['progress'] = $this->calculateConversationProgress($conversation_id, $messages);
            }

            $this->sendJsonResponse($response);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle get progress request
     */
    private function handleGetProgress()
    {
        $user_id = $this->validateUserOrFail();

        $conversation_id = $_GET['conversation_id'] ?? null;
        if (!$conversation_id) {
            $this->sendJsonResponse(['error' => 'Conversation ID required'], 400);
            return;
        }

        $section_id = $this->model->getSectionId();

        try {
            // Verify conversation ownership
            $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
            if (!$conversation) {
                $this->sendJsonResponse(['error' => 'Conversation not found'], 404);
                return;
            }

            // Check if progress tracking is enabled
            if (!$this->model->isProgressTrackingEnabled()) {
                $this->sendJsonResponse(['error' => 'Progress tracking is not enabled'], 400);
                return;
            }

            // Get messages for progress calculation
            $messages = $this->llm_service->getConversationMessages($conversation_id) ?: [];

            // Calculate progress
            $progress = $this->calculateConversationProgress($conversation_id, $messages);

            $this->sendJsonResponse(['progress' => $progress]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle debug progress request - for troubleshooting topic extraction.
     * Only available when DEBUG mode is enabled (security: prevents system prompt exposure).
     */
    private function handleDebugProgress()
    {
        if (!defined('DEBUG') || !DEBUG) {
            $this->sendJsonResponse(['error' => 'Debug endpoint is only available in DEBUG mode'], 403);
            return;
        }

        $user_id = $this->validateUserOrFail();
        $conversation_id = $_GET['conversation_id'] ?? null;
        $section_id = $this->model->getSectionId();

        try {
            $context = $this->model->getConversationContext();
            $debug = $this->progress_tracking_service->debugTopicExtraction($context);

            $debug['progress_tracking_enabled'] = $this->model->isProgressTrackingEnabled();
            $debug['section_id'] = $section_id;
            $debug['conversation_id'] = $conversation_id;
            $debug['raw_context_full'] = $context;

            if ($conversation_id) {
                $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
                if ($conversation) {
                    $messages = $this->llm_service->getConversationMessages($conversation_id) ?: [];
                    $userMessages = array_filter($messages, function ($m) {
                        return isset($m['role']) && $m['role'] === 'user';
                    });
                    $debug['total_messages'] = count($messages);
                    $debug['user_messages'] = count($userMessages);
                    $debug['user_message_contents'] = array_map(function ($m) {
                        return substr($m['content'], 0, 200);
                    }, array_values($userMessages));
                }
            }

            $this->sendJsonResponse(['debug' => $debug]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /* Speech-to-Text *********************************************************/

    /**
     * Handle speech-to-text transcription request
     * 
     * Receives audio data from the client and returns transcribed text.
     * This is completely separate from the LLM chat functionality and
     * only provides voice-to-text conversion for easier message input.
     * 
     * No permanent storage of audio data (privacy-first approach).
     */
    private function handleSpeechTranscribe()
    {
        // Validate user is logged in
        $user_id = $this->validateUserOrFail();

        // Check if speech-to-text is enabled for this section
        if (!$this->model->isSpeechToTextEnabled()) {
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'Speech-to-text is not enabled for this chat'
            ], 400);
            return;
        }

        // Check if audio model is configured
        $speechModel = $this->model->getSpeechToTextModel();
        if (empty($speechModel)) {
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'No speech-to-text model configured'
            ], 400);
            return;
        }

        // Validate audio file was uploaded
        if (!isset($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
            $uploadError = isset($_FILES['audio']) ? $_FILES['audio']['error'] : 'No file';
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'No audio file provided or upload failed (error: ' . $uploadError . ')'
            ], 400);
            return;
        }

        $audioFile = $_FILES['audio'];

        // Validate file size
        if ($audioFile['size'] > LLM_MAX_AUDIO_SIZE) {
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'Audio file too large. Maximum size is 25MB.'
            ], 400);
            return;
        }

        // Validate MIME type
        $mimeType = $audioFile['type'] ?? '';
        if (!$this->speech_service->isValidAudioType($mimeType)) {
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'Invalid audio format. Supported: WebM/Opus, OGG/Opus, M4A/MP4, MP3, FLAC'
            ], 400);
            return;
        }

        try {
            // Get context information for file naming
            $section_id = $this->model->getSectionId();
            $conversation_id = $_POST['conversation_id'] ?? null;

            // Get user's language from session for better transcription accuracy
            $language = $this->speech_service->getUserLanguage();

            // Save audio file and transcribe
            // Audio files are saved with naming: {user_id}_{section_id}_{conversation_id}_audio_{timestamp}_{random}.{ext}
            $result = $this->speech_service->saveAndTranscribeAudio(
                $audioFile,
                $user_id,
                $section_id,
                $conversation_id,
                $speechModel,
                $language,
                true  // Keep the audio file after transcription
            );

            // Return the result (includes audio_file info); a refusal carries its own status
            $status = !empty($result['success']) ? null : LlmSpeechToTextService::failureStatus($result);
            $this->sendJsonResponse($result, $status ?? 200);

        } catch (Exception $e) {
            LlmErrorReporter::log('Speech transcription', $e);
            $this->sendJsonResponse([
                'success' => false,
                'error' => 'Speech transcription failed. Please try again.'
            ], 500);
        }
    }

    /**
     * Calculate progress for a conversation
     * 
     * @param int $conversation_id Conversation ID
     * @param array $messages Conversation messages
     * @param bool $include_debug Include debug information in response
     * @return array Progress data
     */
    private function calculateConversationProgress($conversation_id, $messages, $include_debug = false)
    {
        $config = $this->model->getProgressTrackingConfig();
        $config['section_id'] = $this->model->getSectionId();

        return $this->progress_tracking_service->calculateAndUpdateProgress(
            $conversation_id,
            $messages,
            $this->model->getConversationContext(),
            $config,
            $include_debug
        );
    }

    /**
     * Handle get conversations list request
     */
    private function handleGetConversations()
    {
        set_time_limit(10);

        $user_id = $this->validateUserOrFail();
        $section_id = $this->model->getSectionId();

        try {
            $conversation_limit = (int) $this->model->getConversationLimit();
            if ($conversation_limit <= 0) {
                $conversation_limit = 50;
            }

            $conversations = $this->llm_service->getUserConversations(
                $user_id,
                $conversation_limit,
                $this->model->getConfiguredModel(),
                $section_id
            );

            if (!is_array($conversations)) {
                $conversations = [];
            }

            $this->sendJsonResponse(['conversations' => $conversations]);
        } catch (Exception $e) {
            LlmErrorReporter::log('Loading conversations for user ' . $user_id, $e);
            $this->sendJsonResponse(['error' => 'Failed to load conversations'], 500);
        }
    }

    /**
     * Handle start auto conversation request (client-initiated auto-start).
     *
     * Supports two modes:
     * - No conversation_id: first-visit path (create + seed when no chats exist).
     * - With conversation_id: seed an existing empty conversation (e.g. New Chat).
     */
    private function handleStartAutoConversation()
    {
        $user_id = $this->model->getUserId();
        if (!$user_id) {
            $this->sendJsonResponse(['error' => 'User not authenticated'], 401);
            return;
        }

        if (!$this->model->isAutoStartConversationEnabled()) {
            $this->sendJsonResponse(['error' => 'Auto-start conversation is not enabled'], 400);
            return;
        }

        $section_id = $this->model->getSectionId();
        $conversation_id = $_GET['conversation_id'] ?? $_POST['conversation_id'] ?? null;

        try {
            if ($conversation_id) {
                $conversation = $this->llm_service->getConversation($conversation_id, $user_id, $section_id);
                if (!$conversation) {
                    $this->sendJsonResponse(['error' => 'Conversation not found'], 404);
                    return;
                }

                $existing_messages = $this->llm_service->getConversationMessages($conversation_id, 1);
                if (!empty($existing_messages)) {
                    $messages = $this->llm_service->getConversationMessages($conversation_id, 50);
                    $this->sendJsonResponse([
                        'success' => true,
                        'already_started' => true,
                        'conversation' => $conversation,
                        'messages' => $messages
                    ]);
                    return;
                }

                // Seeding may call the model; never do that in a blocked conversation
                if ($this->guardConversationBlocked($conversation_id)) {
                    return;
                }

                $this->performAutoStartConversation($conversation_id);
            } else {
                // First-visit path: only when the user has no active conversation yet
                if ($this->model->getCurrentConversation()) {
                    $this->sendJsonResponse(['error' => 'Conversation already exists'], 400);
                    return;
                }

                if ($this->model->isConversationsListEnabled()) {
                    $user_conversations = $this->llm_service->getUserConversations(
                        $user_id,
                        1,
                        $this->model->getConfiguredModel(),
                        $section_id
                    );
                    if (!empty($user_conversations)) {
                        $this->sendJsonResponse(['error' => 'Conversations already exist'], 400);
                        return;
                    }
                }

                if ($this->guardConversationBlocked(null)) {
                    return;
                }

                $this->performAutoStartConversation();
            }

            $session_key = 'llm_auto_started_' . $section_id;
            $auto_started_id = $_SESSION[$session_key] ?? null;
            if (!$auto_started_id) {
                $this->sendJsonResponse(['error' => 'Auto-start did not create a conversation'], 500);
                return;
            }

            $conversation = $this->llm_service->getConversation($auto_started_id, $user_id, $section_id);
            $messages = $this->llm_service->getConversationMessages($auto_started_id, 50);
            // Keep session for get_auto_started fallback; client primarily uses this payload.

            $this->sendJsonResponse([
                'success' => true,
                'conversation' => $conversation,
                'messages' => $messages ?: []
            ]);
        } catch (Exception $e) {
            $this->sendExceptionResponse($e);
        }
    }

    /**
     * Handle get auto-started conversation request
     */
    private function handleGetAutoStarted()
    {
        $user_id = $this->model->getUserId();
        if (!$user_id) {
            $this->sendJsonResponse(['auto_started' => false]);
            return;
        }

        $session_key = 'llm_auto_started_' . $this->model->getSectionId();
        if (!isset($_SESSION[$session_key]) || empty($_SESSION[$session_key])) {
            $this->sendJsonResponse(['auto_started' => false]);
            return;
        }

        $auto_started_conversation_id = $_SESSION[$session_key];
        $conversation = $this->llm_service->getConversation($auto_started_conversation_id, $user_id);

        if (!$conversation) {
            unset($_SESSION[$session_key]);
            $this->sendJsonResponse(['auto_started' => false]);
            return;
        }

        $messages = $this->llm_service->getConversationMessages($auto_started_conversation_id, 50);
        if (empty($messages)) {
            $this->sendJsonResponse(['auto_started' => false]);
            return;
        }

        // Clear session flag after returning data
        unset($_SESSION[$session_key]);

        $this->sendJsonResponse([
            'auto_started' => true,
            'conversation' => $conversation,
            'messages' => $messages
        ]);
    }

    /* Auto-Start *************************************************************/

    /**
     * Perform auto-start conversation.
     *
     * @param int|null $conversation_id Existing empty conversation to seed, or null to create one
     * @throws Exception on failure (caller returns HTTP error to client)
     */
    private function performAutoStartConversation($conversation_id = null)
    {
        $user_id = $this->model->getUserId();
        if (!$user_id) {
            throw new Exception('User not authenticated');
        }

        $rate_data = $this->llm_service->checkRateLimit($user_id);
        $section_id = $this->model->getSectionId();

        if ($conversation_id) {
            $conversation_id = (int) $conversation_id;
        } else {
            $conversation_id = $this->llm_service->getOrCreateConversationForModel(
                $user_id,
                $this->model->getConfiguredModel(),
                $this->model->getLlmTemperature(),
                $this->model->getLlmMaxTokens(),
                $section_id
            );

            // Title of a freshly created / first-visit conversation: the section's
            // default_chat_title; the date is added only where the conversation list
            // needs titles that can be told apart.
            $title = trim($this->model->get_db_field('default_chat_title', '')) ?: 'AI Assistant';
            if ($this->model->isConversationsListEnabled()) {
                $title .= ' - ' . date('M j, H:i');
            }
            $this->llm_service->updateConversation($conversation_id, $user_id, ['title' => $title]);
        }

        $context_messages = $this->context_service->buildContextMessages();

        if ($this->model->isFormModeEnabled()) {
            $this->performFormModeAutoStart($conversation_id, $user_id, $context_messages, $rate_data);
        } else {
            $auto_start_message = $this->model->getAutoStartMessage();

            $this->llm_service->addMessage(
                $conversation_id,
                'assistant',
                $auto_start_message,
                null,
                $this->model->getConfiguredModel(),
                null,
                null,
                $context_messages
            );

            $this->llm_service->updateRateLimit($user_id, $rate_data, $conversation_id);

            $session_key = 'llm_auto_started_' . $section_id;
            $_SESSION[$session_key] = $conversation_id;
        }
    }

    /**
     * Perform form mode auto-start
     */
    private function performFormModeAutoStart($conversation_id, $user_id, $context_messages, $rate_data)
    {
        try {
            $initial_prompt = [
                [
                    'role' => 'user',
                    'content' => 'Please start the conversation by providing the first form for me to fill out.'
                ]
            ];

            $api_messages = array_merge($context_messages, $initial_prompt);
            $model = $this->model->getConfiguredModel();
            $temperature = $this->model->getLlmTemperature();
            $max_tokens = $this->model->getLlmMaxTokens();

            $response = $this->llm_service->callLlmApi(
                $api_messages,
                $model,
                $temperature,
                $max_tokens,
                [
                    'conversation_id' => $conversation_id,
                    'sent_context' => $context_messages,
                    'is_validated' => true,
                    'reasoning_effort' => $this->model->getLlmReasoningEffort(),
                ]
            );

            // Response is normalized by provider
            if (isset($response['content'])) {
                $this->llm_service->updateRateLimit($user_id, $rate_data, $conversation_id);

                $session_key = 'llm_auto_started_' . $this->model->getSectionId();
                $_SESSION[$session_key] = $conversation_id;
            } else {
                error_log('LLM Form Mode Auto-start: Invalid LLM response');
                $this->llm_service->addMessage(
                    $conversation_id,
                    'assistant',
                    'I apologize, but I was unable to generate the initial form. Please try refreshing the page.',
                    null,
                    $model,
                    null,
                    null,
                    $context_messages
                );

                $session_key = 'llm_auto_started_' . $this->model->getSectionId();
                $_SESSION[$session_key] = $conversation_id;
            }

        } catch (Exception $e) {
            LlmErrorReporter::log('Form mode auto-start', $e);
            throw $e;
        }
    }

    /* Helper Methods *********************************************************/

    /**
     * Check if conversation is blocked and send error response if so
     * 
     * @param string|null $conversation_id The conversation ID to check
     * @return bool True if conversation is blocked (response already sent)
     */
    private function guardConversationBlocked($conversation_id)
    {
        $user_id = $this->model->getUserId();
        try {
            // A detection anywhere locks the user out of every LLM, new conversations included
            $user_blocked = $this->danger_detection_service->isUserBlocked($user_id);
            $blocked = !$user_blocked && $conversation_id
                && $this->danger_detection_service->isConversationBlocked($conversation_id, $user_id);
        } catch (Exception $e) {
            // "Could not check" is not "not blocked": stop before anything reaches the LLM
            $this->sendExceptionResponse($e);
            return true;
        }
        if ($user_blocked) {
            $this->sendJsonResponse([
                'blocked' => true,
                'type' => 'danger_detected',
                'message' => $this->danger_detection_service->getBlockedMessage(),
                'error' => 'User blocked'
            ]);
            return true;
        }
        if ($blocked) {
            $this->sendJsonResponse([
                'blocked' => true,
                'type' => 'conversation_blocked',
                'message' => 'This conversation has been blocked due to safety concerns. Please start a new conversation.',
                'error' => 'Conversation blocked'
            ]);
            return true;
        }
        return false;
    }

    /**
     * Send a JSON error for a failed request without leaking internals.
     *
     * Messages written for the participant (rate limits, input validation,
     * missing conversation) are passed through; everything else - provider
     * errors, SQL/runtime exceptions - is logged and replaced by a generic text.
     *
     * @param Exception $e The caught exception
     */
    private function sendExceptionResponse(Exception $e)
    {
        if ($e instanceof LlmRateLimitException) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 429);
        } elseif ($e instanceof LlmValidationException) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 400);
        } elseif ($e instanceof LlmException && !($e instanceof LlmApiException) && $e->getCode() === 404) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 404);
        } else {
            LlmErrorReporter::log('Chat ' . ($this->current_action ?? 'request'), $e);
            $this->sendJsonResponse(['error' => LlmErrorReporter::userMessage($this->model->get_services()->get_db())], 500);
        }
    }

    /**
     * Validate user is authenticated or send error response
     * 
     * @return int User ID
     */
    private function validateUserOrFail()
    {
        $user_id = $this->model->getUserId();
        if (!$user_id) {
            $this->sendJsonResponse(['error' => 'User not authenticated'], 401);
            $this->model->get_services()->get_router()->log_user_activity();
            if (function_exists('uopz_allow_exit')) {
                uopz_allow_exit(true);
            }
            exit;
        }
        return $user_id;
    }

    /**
     * Save form data to SelfHelp UserInput system
     */
    /**
     * Dispatch a memory update from this chat form submission if the memory system is enabled.
     * When data saving is disabled on this section, this is the only memory trigger path;
     * otherwise form-actions on the saved data can also trigger memory updates.
     */
    private function dispatchMemoryUpdateIfEnabled($form_values, $readable_text, $user_id, $section_id, $conversation_id, $message_id)
    {
        try {
            require_once __DIR__ . "/../../../service/LlmMemoryConfigService.php";
            require_once __DIR__ . "/../../../service/LlmMemoryTriggerService.php";

            $config_service = new LlmMemoryConfigService($this->model->get_services());
            $rule_ids = $this->model->getMemoryRuleIds();
            if (empty($rule_ids) || !$config_service->isMemoryEnabled()) {
                return;
            }

            $trigger_service = new LlmMemoryTriggerService($this->model->get_services(), $config_service);
            $normalized = $trigger_service->normalizeLlmChatFormPayload(
                $form_values, $readable_text, $user_id, $section_id, $conversation_id, $message_id
            );

            // Run the section's rules as a scheduled job (listed under Scheduled Jobs).
            $trigger_service->scheduleRuleJob(
                $rule_ids,
                $normalized,
                true,
                'LLM Memory Update (chat section ' . (int)$section_id . ')'
            );
        } catch (Exception $e) {
            LlmErrorReporter::log('Memory dispatch for a chat form', $e);
        }
    }

    /**
     * Run the section's memory rules (memory_rule_ids) in the background after an
     * answered chat message (v1.12.0), e.g. "call me Stefan". A scheduled job (listed
     * under Scheduled Jobs) gets the exchange as source `llm_chat_message`; each rule
     * decides what is worth keeping. The reply is not delayed: the job starts a
     * detached worker. Guests share one account and get no memory.
     *
     * @param string $user_message The participant's message
     * @param string $assistant_text The answer the participant sees
     * @param int $conversation_id
     * @param int|null $message_id Logged assistant message (makes the event unique)
     */
    private function scheduleChatMessageMemory($user_message, $assistant_text, $conversation_id, $message_id)
    {
        try {
            $user_id = (int)$this->model->getUserId();
            $rule_ids = $this->model->getMemoryRuleIds();
            if ($user_id <= 0 || empty($rule_ids) || $this->llm_service->isGuestUser($user_id)) {
                return;
            }
            require_once __DIR__ . "/../../../service/LlmMemoryConfigService.php";
            require_once __DIR__ . "/../../../service/LlmMemoryTriggerService.php";

            $config_service = new LlmMemoryConfigService($this->model->get_services());
            if (!$config_service->isMemoryEnabled()) {
                return;
            }
            $section_id = (int)$this->model->getSectionId();
            $trigger_service = new LlmMemoryTriggerService($this->model->get_services(), $config_service);
            $normalized = $trigger_service->normalizeSourcePayload(
                LLM_MEMORY_SOURCE_LLM_CHAT_MESSAGE,
                array('section_id' => $section_id, 'conversation_id' => (int)$conversation_id, 'message_id' => (int)$message_id),
                array('user_message' => (string)$user_message, 'assistant_message' => (string)$assistant_text),
                $user_id,
                "Participant: " . $user_message . "\n\nAssistant: " . $assistant_text
            );
            $trigger_service->scheduleRuleJob(
                $rule_ids,
                $normalized,
                true,
                'LLM Memory Update (chat message, section ' . $section_id . ')'
            );
        } catch (Exception $e) {
            LlmErrorReporter::log('Memory dispatch for a chat message', $e);
        }
    }

    /**
     * Persist form-mode field values into the dataTables system via UserInput.
     *
     * @param array $form_values     Key-value pairs from the LLM-generated form response.
     * @param int   $user_id         User ID.
     * @param int   $message_id      LLM message ID linked to this form submission.
     * @param int   $conversation_id Conversation ID.
     * @return int|false Saved record ID, or false on failure.
     */
    private function saveFormDataToUserInput($form_values, $user_id, $message_id, $conversation_id)
    {
        try {
            $section_id = $this->model->getSectionId();
            $save_mode = $this->model->getDataSaveMode();
            $own_entries_only = $this->model->getOwnEntriesOnly();

            $record_id = $this->data_saving_service->saveFormData(
                $section_id,
                $user_id,
                $form_values,
                [],
                $message_id,
                $conversation_id,
                $save_mode,
                $own_entries_only
            );

            if ($record_id) {
                $this->llm_service->updateMessage($message_id, ['id_dataRows' => $record_id]);
                if (defined('DEBUG') && DEBUG) {
                    error_log("LLM: Form data saved to dataRow {$record_id} for message {$message_id}");
                }
            }
        } catch (Exception $e) {
            LlmErrorReporter::log('Saving chat form data', $e);
        }
    }

    /**
     * Delegate topic confirmation processing to the progress tracking service
     */
    private function handleTopicConfirmationIfApplicable($form_values, $conversation_id, $section_id)
    {
        $this->progress_tracking_service->processTopicConfirmation(
            $form_values,
            $conversation_id,
            $section_id,
            $this->model->getConversationContext()
        );
    }

    /**
     * Extract message content from a fallback response structure
     * 
     * When LLM API fails completely, LlmResponseService creates a fallback
     * structure that needs to be converted to a displayable message.
     * 
     * @param array $fallback_data The fallback response data
     * @return string Message content to display
     */
    private function extractMessageFromFallback($fallback_data)
    {
        // Try to get text from text_blocks
        if (isset($fallback_data['content']['text_blocks'])) {
            $texts = [];
            foreach ($fallback_data['content']['text_blocks'] as $block) {
                if (isset($block['content'])) {
                    $texts[] = $block['content'];
                }
            }
            if (!empty($texts)) {
                return implode("\n\n", $texts);
            }
        }

        // Try direct content field
        if (isset($fallback_data['content']) && is_string($fallback_data['content'])) {
            return $fallback_data['content'];
        }

        // Fallback to generic error message
        return '[API ERROR] LLM API request failed - no response received';
    }

    /**
     * Hook: log API activity before sending response
     */
    protected function beforeSendJsonResponse()
    {
        $this->logApiActivity();
    }

    /**
     * Log API activity
     */
    private function logApiActivity()
    {
        // Skip logging for frequent read-only operations
        $skip_logging_actions = ['get_conversations', 'get_conversation', 'get_config', 'get_auto_started'];
        if (in_array($this->current_action, $skip_logging_actions)) {
            return;
        }

        if (empty($this->current_action)) {
            return;
        }

        $user_id = $this->model->getUserId();
        if (!$user_id) {
            return;
        }

        try {
            $db = $this->model->get_services()->get_db();
            $exec_time = microtime(true) - $this->request_start_time;

            $params = [];
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (isset($_POST['conversation_id'])) {
                    $params['conversation_id'] = $_POST['conversation_id'];
                }
                if (isset($_POST['action'])) {
                    $params['action'] = $_POST['action'];
                }
            } else {
                if (isset($_GET['conversation_id'])) {
                    $params['conversation_id'] = $_GET['conversation_id'];
                }
                if (isset($_GET['action'])) {
                    $params['action'] = $_GET['action'];
                }
            }

            $url = $_SERVER['REQUEST_URI'] ?? '';
            if (strlen($url) > 200) {
                $url = substr($url, 0, 197) . '...';
            }

            $db->insert("user_activity", [
                "id_users" => $user_id,
                "url" => $url,
                "id_type" => 2,
                "exec_time" => $exec_time,
                "keyword" => 'llm_api_' . $this->current_action,
                "params" => json_encode($params),
                "mobile" => 0
            ]);
        } catch (Exception $e) {
            LlmErrorReporter::log('API activity logging', $e);
        }
    }
}
?>
