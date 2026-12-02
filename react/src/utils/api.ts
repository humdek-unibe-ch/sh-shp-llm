/**
 * API Utility Functions for LLM Chat
 * ===================================
 * 
 * Provides API communication layer for the LLM Chat React component.
 * Uses the same endpoint strategy as the vanilla JS implementation:
 * - All requests go through the current page's controller
 * - Uses window.location for URL construction (security through SelfHelp's ACL)
 * 
 * @module utils/api
 */

import type {
  Conversation,
  Message,
  GetConversationsResponse,
  GetConversationResponse,
  SendMessageResponse,
  NewConversationResponse,
  DeleteConversationResponse,
  SelectedFile,
  AdminConversationsResponse,
  AdminFiltersResponse,
  AdminMessagesResponse,
  LlmChatConfig,
  FormSubmissionResponse,
  GetProgressResponse
} from '../types';

// ============================================================================
// CONFIG API RESPONSE TYPES
// ============================================================================

interface GetConfigResponse {
  config?: LlmChatConfig;
  error?: string;
}

// ============================================================================
// CSRF TOKEN
// ============================================================================

let sessionCsrfToken = '';

/**
 * Remember the session's CSRF token (the page hands it over with its configuration)
 * so every request below carries it in the X-CSRF-Token header. A header, not a form
 * field: the LLM form posts are saved as data by the core, and JSON bodies have no
 * fields at all. Nothing is sent while the token is empty.
 *
 * @param token - Session CSRF token, or nothing to forget it
 */
export function setCsrfToken(token?: string | null): void {
  sessionCsrfToken = typeof token === 'string' ? token : '';
}

/**
 * Headers proving a request comes from one of this site's own pages.
 * Spread them into the headers of any fetch to the plugin's controllers.
 *
 * @returns The token header, or no headers while there is no token
 */
export function csrfHeaders(): Record<string, string> {
  return sessionCsrfToken ? { 'X-CSRF-Token': sessionCsrfToken } : {};
}

// ============================================================================
// LLM UNAVAILABLE MESSAGE
// ============================================================================

let llmErrorMessage = 'Oops, something went wrong. Please try again later.';

/**
 * Remember the participant-facing text for a failed LLM request: the global
 * `llm_error_message` of the LLM settings, in the participant's language
 * (v1.12.0). Shown instead of technical text (HTTP status, network errors).
 *
 * @param text - Configured text; empty keeps the built-in default
 */
export function setLlmErrorMessage(text?: string | null): void {
  if (typeof text === 'string' && text.trim() !== '') {
    llmErrorMessage = text;
  }
}

/** @returns The text shown when an LLM request fails */
export function getLlmErrorMessage(): string {
  return llmErrorMessage;
}

/** fetch() that turns a network failure (offline, timeout, aborted proxy) into the friendly text. */
async function fetchOrFail(input: string, init: RequestInit): Promise<Response> {
  try {
    return await fetch(input, init);
  } catch (e) {
    console.warn('LLM request failed:', e);
    throw new Error(llmErrorMessage);
  }
}

// ============================================================================
// API REQUEST HELPERS
// ============================================================================

/**
 * Build URL with action parameter
 * Uses current window.location to maintain security context
 * 
 * @param action - The action to append as query parameter
 * @param extraParams - Additional query parameters
 * @returns URL string with action parameter
 */
function buildUrl(action: string, extraParams: Record<string, string> = {}): string {
  const url = new URL(window.location.href);
  url.searchParams.set('action', action);
  
  Object.entries(extraParams).forEach(([key, value]) => {
    url.searchParams.set(key, value);
  });
  
  return url.toString();
}

/**
 * Make a GET request to the controller
 *
 * @param action - The action to perform
 * @param params - Additional query parameters
 * @returns Promise resolving to JSON response
 */
async function apiGet<T>(action: string, params: Record<string, string> = {}): Promise<T> {
  const url = buildUrl(action, params);

  const response = await fetchOrFail(url, {
    method: 'GET',
    headers: {
      'Accept': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...csrfHeaders()
    },
    credentials: 'same-origin'
  });

  let data;
  try {
    data = await response.json();
  } catch (e) {
    // If we can't parse JSON, fall back to status-based error
    if (!response.ok) {
      throw new Error(llmErrorMessage);
    }
    throw new Error(llmErrorMessage);
  }

  if (!response.ok) {
    // If the response contains an error message, use it
    if (data && typeof data === 'object' && 'error' in data) {
      throw new Error(data.error);
    }
    // Otherwise use the HTTP status
    throw new Error(llmErrorMessage);
  }

  return data;
}

/**
 * Make a POST request to the controller
 * Supports both JSON and FormData payloads
 *
 * @param formData - FormData object with request data
 * @returns Promise resolving to JSON response
 */
async function apiPost<T>(formData: FormData): Promise<T> {
  const response = await fetchOrFail(window.location.pathname, {
    method: 'POST',
    body: formData,
    headers: {
      'Accept': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...csrfHeaders()
    },
    credentials: 'same-origin'
  });

  let data;
  try {
    data = await response.json();
  } catch (e) {
    // If we can't parse JSON, fall back to status-based error
    if (!response.ok) {
      throw new Error(llmErrorMessage);
    }
    throw new Error(llmErrorMessage);
  }

  if (!response.ok) {
    // If the response contains an error message, use it
    if (data && typeof data === 'object' && 'error' in data) {
      throw new Error(data.error);
    }
    // Otherwise use the HTTP status
    throw new Error(llmErrorMessage);
  }

  return data;
}

// ============================================================================
// CONFIG API
// ============================================================================

/**
 * Config API namespace
 * Fetches chat configuration from the server
 */
export const configApi = {
  /**
   * Load chat configuration for the current user and section
   * Calls: ?action=get_config&section_id={sectionId}
   *
   * @param sectionId - The section ID to get configuration for
   * @returns Promise resolving to LlmChatConfig
   */
  async get(sectionId?: string | number): Promise<LlmChatConfig> {
    const params = sectionId ? { section_id: sectionId.toString() } : undefined;
    const response = await apiGet<GetConfigResponse>('get_config', params);

    if (response.error) {
      throw new Error(response.error);
    }

    if (!response.config) {
      throw new Error('No configuration returned');
    }

    // The page's own data attribute carries it too; keep whichever arrives
    if (response.config.csrfToken) {
      setCsrfToken(response.config.csrfToken);
    }
    setLlmErrorMessage(response.config.llmErrorMessage);

    return response.config;
  }
};

// ============================================================================
// CONVERSATIONS API
// ============================================================================

/**
 * Create conversations API with section ID support
 * Each chat instance should use its own API instance with its section ID
 * 
 * @param sectionId - The section ID for this chat instance
 */
export function createConversationsApi(sectionId?: number) {
  return {
    /**
     * Load all conversations for the current user
     * Calls: ?action=get_conversations&section_id=XXX
     * 
     * @returns Promise resolving to array of conversations
     */
    async getAll(): Promise<Conversation[]> {
      const params: Record<string, string> = {};
      if (sectionId !== undefined) {
        params.section_id = String(sectionId);
      }
      const response = await apiGet<GetConversationsResponse>('get_conversations', params);
      
      if (response.error) {
        throw new Error(response.error);
      }
      
      return response.conversations || [];
    },
    
    /**
     * Create a new conversation
     * Calls: POST action=new_conversation
     *
     * @param title - Conversation title
     * @returns Promise resolving to the new conversation ID
     */
    async create(title: string): Promise<string> {
      const formData = new FormData();
      formData.append('action', 'new_conversation');
      formData.append('title', title);
      if (sectionId !== undefined) {
        formData.append('section_id', String(sectionId));
      }
      
      const response = await apiPost<NewConversationResponse>(formData);
      
      if (response.error) {
        throw new Error(response.error);
      }
      
      if (!response.conversation_id) {
        throw new Error(llmErrorMessage);
      }
      
      return response.conversation_id;
    },
    
    /**
     * Delete a conversation
     * Calls: POST action=delete_conversation
     * 
     * @param conversationId - ID of conversation to delete
     */
    async delete(conversationId: string): Promise<void> {
      const formData = new FormData();
      formData.append('action', 'delete_conversation');
      formData.append('conversation_id', conversationId);
      if (sectionId !== undefined) {
        formData.append('section_id', String(sectionId));
      }
      
      const response = await apiPost<DeleteConversationResponse>(formData);
      
      if (response.error) {
        throw new Error(response.error);
      }
    }
  };
}

// ============================================================================
// MESSAGES API
// ============================================================================

/**
 * Create messages API with section ID support
 * Each chat instance should use its own API instance with its section ID
 * 
 * @param sectionId - The section ID for this chat instance
 */
export function createMessagesApi(sectionId?: number) {
  return {
    /**
     * Load messages for a conversation
     * Calls: ?action=get_conversation&conversation_id=XXX&section_id=YYY
     * 
     * @param conversationId - Conversation ID
     * @returns Promise resolving to conversation and messages
     */
    async getByConversation(conversationId: string): Promise<{
      conversation: Conversation;
      messages: Message[];
    }> {
      const params: Record<string, string> = { conversation_id: conversationId };
      if (sectionId !== undefined) {
        params.section_id = String(sectionId);
      }
      const response = await apiGet<GetConversationResponse>('get_conversation', params);
      
      if (response.error) {
        throw new Error(response.error);
      }
      
      if (!response.conversation || !response.messages) {
        throw new Error(llmErrorMessage);
      }
      
      return {
        conversation: response.conversation,
        messages: response.messages
      };
    },
    
    /**
     * Send a message
     * Calls: POST action=send_message
     *
     * @param message - Message content
     * @param conversationId - Conversation ID (optional, creates new if not provided)
     * @param files - Array of files to attach
     * @returns Promise resolving to send result
     */
    async send(
      message: string,
      conversationId: string | null,
      files: SelectedFile[] = []
    ): Promise<SendMessageResponse> {
      const formData = new FormData();
      formData.append('action', 'send_message');
      formData.append('message', message);
      if (sectionId !== undefined) {
        formData.append('section_id', String(sectionId));
      }

      if (conversationId) {
        formData.append('conversation_id', conversationId);
      }

      // Add files to FormData
      files.forEach((item) => {
        formData.append('uploaded_files[]', item.file, item.file.name);
      });

      return apiPost<SendMessageResponse>(formData);
    }
  };
}

// ============================================================================
// FORM MODE API
// ============================================================================

/**
 * Create form API with section ID support
 * Each chat instance should use its own API instance with its section ID
 * 
 * @param sectionId - The section ID for this chat instance
 */
export function createFormApi(sectionId?: number) {
  return {
    /**
     * Submit form selections
     * Calls: POST action=submit_form
     *
     * @param formValues - Object mapping field IDs to selected values
     * @param readableText - Human-readable text representation of selections
     * @param conversationId - Conversation ID (optional, creates new if not provided)
     * @returns Promise resolving to form submission result
     */
    async submit(
      formValues: Record<string, string | string[]>,
      readableText: string,
      conversationId: string | null
    ): Promise<FormSubmissionResponse> {
      const formData = new FormData();
      formData.append('action', 'submit_form');
      formData.append('form_values', JSON.stringify(formValues));
      formData.append('readable_text', readableText);
      if (sectionId !== undefined) {
        formData.append('section_id', String(sectionId));
      }

      if (conversationId) {
        formData.append('conversation_id', conversationId);
      }

      return apiPost<FormSubmissionResponse>(formData);
    }
  };
}

// ============================================================================
// ADMIN API
// ============================================================================

// ============================================================================
// CONTINUE CONVERSATION API
// ============================================================================

/**
 * Create continue conversation API with section ID support
 * Used in form mode when the AI response doesn't contain a form
 * 
 * @param sectionId - The section ID for this chat instance
 */
export function createContinueApi(sectionId?: number) {
  return {
    /**
     * Continue the conversation (triggers next LLM response)
     * Calls: POST action=continue_conversation
     *
     * @param conversationId - The conversation ID to continue
     * @returns Promise resolving to the response
     */
    async continue(
      conversationId: string
    ): Promise<SendMessageResponse> {
      const formData = new FormData();
      formData.append('action', 'continue_conversation');
      formData.append('conversation_id', conversationId);
      if (sectionId !== undefined) {
        formData.append('section_id', String(sectionId));
      }

      return apiPost<SendMessageResponse>(formData);
    }
  };
}

// ============================================================================
// AUTO-START API
// ============================================================================

interface AutoStartedResponse {
  auto_started: boolean;
  conversation?: Conversation;
  messages?: Message[];
  error?: string;
}

interface AutoStartResult {
  success: boolean;
  error?: string;
  already_started?: boolean;
  conversation?: Conversation;
  messages?: Message[];
}

/**
 * Create auto-start API with section ID support
 *
 * @param sectionId - The section ID for this chat instance
 */
export function createAutoStartApi(sectionId?: number) {
  return {
    /**
     * Check if there's an auto-started conversation for the current session
     * Calls: ?action=get_auto_started&section_id=XXX
     *
     * @returns Promise resolving to auto-start status and data
     */
    async check(): Promise<AutoStartedResponse> {
      const params: Record<string, string> = {};
      if (sectionId !== undefined) {
        params.section_id = String(sectionId);
      }
      return apiGet<AutoStartedResponse>('get_auto_started', params);
    },

    /**
     * Initiate auto-start conversation from client-side
     * Calls: ?action=start_auto_conversation&section_id=XXX[&conversation_id=YYY]
     *
     * @param conversationId - Optional existing empty conversation to seed (New Chat)
     * @returns Promise resolving to success status and seeded conversation data
     */
    async start(conversationId?: string): Promise<AutoStartResult> {
      const params: Record<string, string> = {};
      if (sectionId !== undefined) {
        params.section_id = String(sectionId);
      }
      if (conversationId) {
        params.conversation_id = String(conversationId);
      }

      try {
        const data = await apiGet<AutoStartResult>('start_auto_conversation', params);
        return {
          success: true,
          already_started: data.already_started,
          conversation: data.conversation,
          messages: data.messages
        };
      } catch (error) {
        return {
          success: false,
          error: error instanceof Error ? error.message : 'Failed to start auto conversation'
        };
      }
    }
  };
}

// ============================================================================
// PROGRESS TRACKING API
// ============================================================================

/**
 * Progress tracking API
 * Fetches progress data for a conversation
 */
export const progressApi = {
  /**
   * Get progress data for a conversation
   * Calls: ?action=get_progress&conversation_id=XXX&section_id=YYY
   * 
   * @param conversationId - The conversation ID
   * @param sectionId - The section ID
   * @returns Promise resolving to progress data
   */
  async get(conversationId: string, sectionId?: number): Promise<GetProgressResponse> {
    const params: Record<string, string> = { conversation_id: conversationId };
    if (sectionId !== undefined) {
      params.section_id = String(sectionId);
    }
    return apiGet<GetProgressResponse>('get_progress', params);
  }
};

// ============================================================================
// ADMIN API
// ============================================================================

// Admin action response types
interface AdminActionResponse {
  success?: boolean;
  error?: string;
  message?: string;
}

// Memory admin response types
interface MemoryOverviewResponse {
  enabled: boolean;
  storage_mode: string;
  current_table: string;
  history_table: string;
  rules_count: number;
  enabled_rules: number;
  total_entries: number;
  unique_users: number;
  unique_keys: string[];
  sources_count?: number;
  latest_activity_at?: string | null;
  rules: MemoryRule[];
  recent_activity?: Array<Record<string, unknown>>;
  error?: string;
}

interface MemoryConfigField {
  name: string;
  type: string;
  label: string;
  help: string;
  value: string;
  options?: { value: string; label: string }[];
}

interface MemoryConfigResponse {
  settings: {
    label: string;
    fields: MemoryConfigField[];
  };
  acl: { select: boolean; update: boolean };
  error?: string;
}

interface MemoryRule {
  id: number;
  label?: string;
  enabled: boolean;
  memory_keys?: string[];
  source_type?: string;
  trigger_types?: string[];
  storage_mode_override?: string;
  prompt_binding?: Record<string, string>;
  prompt_template?: string;
  llm_model?: string;
  llm_temperature?: string;
  llm_max_tokens?: string;
}

interface MemoryUserEntry {
  user_id: number;
  user_name?: string;
  user_email?: string;
  memory_count: number;
  last_updated: string | null;
  memory_keys: string[];
}

interface MemoryUsersResponse {
  items: MemoryUserEntry[];
  total: number;
  page: number;
  per_page: number;
  error?: string;
}

interface MemoryUserDetailResponse {
  memory: Record<string, unknown> | null;
  memory_keys: string[];
  error?: string;
}

interface MemoryHistoryEntry {
  [key: string]: unknown;
}

interface MemoryHistoryResponse {
  history: MemoryHistoryEntry[];
  error?: string;
}

interface MemoryRebuildResponse {
  rebuilt_keys?: string[];
  error?: string;
}

interface MemoryRuleRecord {
  id: number;
  label?: string;
  enabled: boolean;
  source_type: string;
  memory_keys: string[];
  trigger_types?: string[];
  storage_mode_override: string;
  data_config: Array<Record<string, unknown>>;
  llm_model: string;
  llm_temperature: string;
  llm_max_tokens: string;
  refresh_sections: Array<number | string>;
  prompt_template?: string;
  prompt_meta_json?: string;
  sources_count?: number;
}

interface MemoryRulesResponse {
  rules: MemoryRuleRecord[];
  error?: string;
}

interface MemoryRuleEditorKey {
  code: string;
  label: string;
  description?: string;
  enabled: boolean;
}

interface MemoryRuleEditorDefaults {
  llm_model: string;
  llm_temperature: string;
  llm_max_tokens: string;
  storage_mode: string;
}

interface MemoryRuleEditorOption {
  value: string;
  label: string;
}

/** A section of a structured memory key: `code` is stored with every item, `hint` goes to the memory model. */
export interface MemoryKeySection {
  code: string;
  label: string;
  hint: string;
}

interface MemoryKeyRecord {
  code: string;
  label: string;
  description?: string;
  enabled: boolean;
  /** Sections of the key; empty = the memory is one flat list of items. */
  sections?: MemoryKeySection[];
  is_default?: boolean;
  rules_count?: number;
  current_rows?: number;
  history_rows?: number;
  can_delete?: boolean;
}

interface MemoryRuleEditorSection {
  id: number;
  name: string;
}

interface MemoryRulesBootstrapResponse {
  rules: MemoryRuleRecord[];
  editor: {
    available_keys: MemoryRuleEditorKey[];
    defaults: MemoryRuleEditorDefaults;
    models: Array<{ id: string; name?: string }>;
    source_types: MemoryRuleEditorOption[];
    storage_modes: MemoryRuleEditorOption[];
    sections: MemoryRuleEditorSection[];
  };
  error?: string;
}

interface MemoryRuleResponse {
  rule: MemoryRuleRecord;
  prompt_bootstrap?: import('../components/prompts/promptTypes').PromptBootstrapData;
  error?: string;
}

interface MemoryKeysResponse {
  keys: MemoryKeyRecord[];
  error?: string;
}

interface MemoryActivityItem {
  record_id: number;
  /** When the source event happened (e.g. the form was submitted). */
  event_at: string;
  /** When the memory update was saved (after the LLM answered). */
  saved_at: string;
  id_users: number;
  user_name: string;
  user_code: string;
  user_email: string;
  /** 0 for manual admin actions. */
  rule_id: number;
  rule_label: string;
  memory_key: string;
  memory_key_label: string;
  update_status: string;
  change_summary: string;
  source_type: string;
  source_label: string;
  source_detail: string;
  triggered_by: {
    type: 'participant' | 'admin';
    label: string;
    name: string;
    email: string;
  };
}

interface MemoryActivityFilters {
  /** Participant search: name, email, validation code or user id. */
  q?: string;
  /** Rule id; "0" selects manual admin actions. */
  rule_id?: string;
  memory_key?: string;
  status?: string;
  source_type?: string;
  /** Inclusive Y-m-d bounds on the event date. */
  date_from?: string;
  date_to?: string;
}

interface MemoryActivityFilterOptions {
  rules: Array<{ id: number; label: string }>;
  memory_keys: Array<{ code: string; label: string }>;
  statuses: Array<{ value: string; label: string }>;
  source_types: Array<{ value: string; label: string }>;
}

interface MemoryActivityResponse {
  items: MemoryActivityItem[];
  total: number;
  page: number;
  per_page: number;
  filter_options?: MemoryActivityFilterOptions;
  error?: string;
}

interface MemorySourcesResponse {
  sources: Array<Record<string, unknown>>;
  error?: string;
}

/** API client for admin api. */
export const adminApi = {
  async getFilters() {
    return apiGet<AdminFiltersResponse>('admin_filters');
  },

  async getConversations(params: {
    page?: number;
    per_page?: number;
    user_id?: string;
    section_id?: string;
    script_id?: string;
    source_type?: string;
    record_id?: string;
    blocked?: string;
    q?: string;
    date_from?: string;
    date_to?: string;
  }) {
    const cleanParams: Record<string, string> = {};
    if (params.page) cleanParams.page = String(params.page);
    if (params.per_page) cleanParams.per_page = String(params.per_page);
    if (params.user_id) cleanParams.user_id = params.user_id;
    if (params.section_id) cleanParams.section_id = params.section_id;
    if (params.script_id) cleanParams.script_id = params.script_id;
    if (params.source_type) cleanParams.source_type = params.source_type;
    if (params.record_id) cleanParams.record_id = params.record_id;
    if (params.blocked) cleanParams.blocked = params.blocked;
    if (params.q) cleanParams.q = params.q;
    if (params.date_from) cleanParams.date_from = params.date_from;
    if (params.date_to) cleanParams.date_to = params.date_to;

    return apiGet<AdminConversationsResponse>('admin_conversations', cleanParams);
  },

  async getMessages(conversationId: string) {
    return apiGet<AdminMessagesResponse>('admin_messages', {
      conversation_id: conversationId
    });
  },

  /**
   * Delete a conversation (soft delete - sets deleted flag)
   * @param conversationId - The conversation ID to delete
   * @param csrfToken - Session CSRF token handed over by the page
   */
  async deleteConversation(conversationId: string, csrfToken?: string): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'admin_delete_conversation');
    formData.append('conversation_id', conversationId);
    formData.append('csrf_token', csrfToken ?? '');
    return apiPost<AdminActionResponse>(formData);
  },

  /**
   * Block a conversation
   * @param conversationId - The conversation ID to block
   * @param reason - Optional reason for blocking
   * @param csrfToken - Session CSRF token handed over by the page
   */
  async blockConversation(conversationId: string, reason?: string, csrfToken?: string): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'admin_block_conversation');
    formData.append('conversation_id', conversationId);
    if (reason) {
      formData.append('reason', reason);
    }
    formData.append('csrf_token', csrfToken ?? '');
    return apiPost<AdminActionResponse>(formData);
  },

  /**
   * Unblock a conversation
   * @param conversationId - The conversation ID to unblock
   * @param csrfToken - Session CSRF token handed over by the page
   */
  async unblockConversation(conversationId: string, csrfToken?: string): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'admin_unblock_conversation');
    formData.append('conversation_id', conversationId);
    formData.append('csrf_token', csrfToken ?? '');
    return apiPost<AdminActionResponse>(formData);
  },

};

/** API client for memory api. */
export const memoryApi = {
  async getOverview(): Promise<MemoryOverviewResponse> {
    return apiGet<MemoryOverviewResponse>('overview');
  },

  async getConfig(): Promise<MemoryConfigResponse> {
    return apiGet<MemoryConfigResponse>('memory_config_get');
  },

  async saveConfig(fields: Record<string, string>): Promise<{ success?: boolean; saved?: string[]; error?: string }> {
    const response = await fetch(window.location.pathname + '?action=memory_config_save', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...csrfHeaders()
      },
      body: JSON.stringify({ fields }),
      credentials: 'same-origin'
    });

    const data = await response.json();
    if (!response.ok) {
      if (data && typeof data === 'object' && 'error' in data) {
        throw new Error(data.error);
      }
      throw new Error(`HTTP ${response.status}: ${response.statusText}`);
    }

    return data;
  },

  async getRules(): Promise<MemoryRulesResponse> {
    return apiGet<MemoryRulesResponse>('rules_list');
  },

  async getRulesBootstrap(): Promise<MemoryRulesBootstrapResponse> {
    return apiGet<MemoryRulesBootstrapResponse>('rules_bootstrap');
  },

  async getRule(ruleId: number): Promise<MemoryRuleResponse> {
    return apiGet<MemoryRuleResponse>('rule_get', { rule_id: String(ruleId) });
  },

  async createRule(rule: Record<string, unknown>, promptTemplate = '', promptMetaJson = '{}', promptChangeNote = ''): Promise<MemoryRuleResponse> {
    const formData = new FormData();
    formData.append('action', 'rule_create');
    formData.append('rule_json', JSON.stringify(rule));
    formData.append('prompt_template', promptTemplate);
    formData.append('prompt_meta_json', promptMetaJson);
    if (promptChangeNote) {
      formData.append('prompt_change_note', promptChangeNote);
    }
    return apiPost<MemoryRuleResponse>(formData);
  },

  async updateRule(ruleId: number, rule: Record<string, unknown>, promptTemplate?: string, promptMetaJson?: string, promptChangeNote?: string): Promise<MemoryRuleResponse> {
    const formData = new FormData();
    formData.append('action', 'rule_update');
    formData.append('rule_id', String(ruleId));
    formData.append('rule_json', JSON.stringify(rule));
    if (promptTemplate !== undefined) {
      formData.append('prompt_template', promptTemplate);
    }
    if (promptMetaJson !== undefined) {
      formData.append('prompt_meta_json', promptMetaJson);
    }
    if (promptChangeNote) {
      formData.append('prompt_change_note', promptChangeNote);
    }
    return apiPost<MemoryRuleResponse>(formData);
  },

  async deleteRule(ruleId: number) {
    const formData = new FormData();
    formData.append('action', 'rule_delete');
    formData.append('rule_id', String(ruleId));
    return apiPost<{ deleted: boolean; error?: string }>(formData);
  },

  async duplicateRule(ruleId: number): Promise<MemoryRuleResponse> {
    const formData = new FormData();
    formData.append('action', 'rule_duplicate');
    formData.append('rule_id', String(ruleId));
    return apiPost<MemoryRuleResponse>(formData);
  },

  async getSources(): Promise<MemorySourcesResponse> {
    return apiGet<MemorySourcesResponse>('sources');
  },

  async getMemoryKeys(): Promise<MemoryKeysResponse> {
    return apiGet<MemoryKeysResponse>('memory_keys');
  },

  async deleteMemoryKey(keyCode: string): Promise<{ deleted?: boolean; error?: string }> {
    const formData = new FormData();
    formData.append('action', 'memory_key_delete');
    formData.append('key_code', keyCode);
    return apiPost<{ deleted?: boolean; error?: string }>(formData);
  },

  async updateMemoryKey(keyCode: string, label: string, description: string, sections: MemoryKeySection[]): Promise<{ key?: MemoryKeyRecord; error?: string }> {
    const formData = new FormData();
    formData.append('action', 'memory_key_update');
    formData.append('key_code', keyCode);
    formData.append('label', label);
    formData.append('description', description);
    formData.append('sections', sections.length > 0 ? JSON.stringify(sections) : '');
    return apiPost<{ key?: MemoryKeyRecord; error?: string }>(formData);
  },

  async getMemoryActivity(params: MemoryActivityFilters & { page?: number; per_page?: number } = {}): Promise<MemoryActivityResponse> {
    // Empty filters are sent on purpose: apiGet copies the page URL into every request and that URL
    // can carry a memory_key (Users tab), which would otherwise act as a hidden activity filter.
    const requestParams: Record<string, string> = {
      q: '',
      rule_id: '',
      memory_key: '',
      status: '',
      source_type: '',
      date_from: '',
      date_to: '',
    };
    Object.entries(params).forEach(([name, value]) => {
      if (value !== undefined) requestParams[name] = String(value);
    });
    return apiGet<MemoryActivityResponse>('memory_activity', requestParams);
  },

  async getUsers(params: { page?: number; per_page?: number; q?: string }): Promise<MemoryUsersResponse> {
    const cleanParams: Record<string, string> = {};
    if (params.page) cleanParams.page = String(params.page);
    if (params.per_page) cleanParams.per_page = String(params.per_page);
    if (params.q) cleanParams.q = params.q;
    return apiGet<MemoryUsersResponse>('memory_users', cleanParams);
  },

  async getUserDetail(userId: string, memoryKey?: string): Promise<MemoryUserDetailResponse> {
    const params: Record<string, string> = { user_id: userId };
    if (memoryKey) params.memory_key = memoryKey;
    return apiGet<MemoryUserDetailResponse>('memory_user_detail', params);
  },

  async getUserHistory(userId: string, memoryKey?: string, limit?: number, offset?: number): Promise<MemoryHistoryResponse> {
    const params: Record<string, string> = { user_id: userId };
    if (memoryKey) params.memory_key = memoryKey;
    if (limit) params.limit = String(limit);
    if (offset) params.offset = String(offset);
    return apiGet<MemoryHistoryResponse>('memory_user_history', params);
  },

  async rerunRule(userId: string, ruleId: number, payload?: Record<string, unknown>): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'memory_rerun_rule');
    formData.append('user_id', userId);
    formData.append('rule_id', String(ruleId));
    if (payload) formData.append('manual_payload_json', JSON.stringify(payload));
    return apiPost<AdminActionResponse>(formData);
  },

  async rebuild(userId: string, payload?: Record<string, unknown>): Promise<MemoryRebuildResponse> {
    const formData = new FormData();
    formData.append('action', 'memory_rebuild');
    formData.append('user_id', userId);
    if (payload) formData.append('payload', JSON.stringify(payload));
    return apiPost<MemoryRebuildResponse>(formData);
  },

  async edit(userId: string, memoryKey: string, memoryText: string, memoryJson: string): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'memory_edit');
    formData.append('user_id', userId);
    formData.append('memory_key', memoryKey);
    formData.append('memory_text', memoryText);
    formData.append('memory_json', memoryJson);
    return apiPost<AdminActionResponse>(formData);
  },

  async delete(userId: string, memoryKey: string): Promise<AdminActionResponse> {
    const formData = new FormData();
    formData.append('action', 'memory_delete');
    formData.append('user_id', userId);
    formData.append('memory_key', memoryKey);
    return apiPost<AdminActionResponse>(formData);
  },
};

// ============================================================================
// ERROR HANDLING
// ============================================================================

/**
 * Handle API errors and extract user-friendly message
 * 
 * @param error - The error object
 * @returns User-friendly error message
 */
export function handleApiError(error: unknown): string {
  if (error instanceof Error) {
    return error.message;
  }
  
  if (typeof error === 'string') {
    return error;
  }
  
  if (error && typeof error === 'object') {
    const errorObj = error as Record<string, unknown>;
    if (typeof errorObj.error === 'string') {
      return errorObj.error;
    }
    if (typeof errorObj.message === 'string') {
      return errorObj.message;
    }
  }
  
  return llmErrorMessage;
}
