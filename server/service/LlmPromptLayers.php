<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * Layers of an LLM request (v1.12.0): ids, labels and kinds of the blocks the context builders
 * assemble. A builder tags each message it creates with `_layer`; a block left out by a setting is
 * emitted as a skipped layer (empty system text + `_skipped` reason). The send path never sees the
 * tags: LlmSystemMessages::merge() drops skipped layers and every key starting with "_". The
 * Prompts hub (LlmPromptStructureService) reads the same tagged list to show the structure, so the
 * hub can never drift from what is sent.
 */
class LlmPromptLayers
{
    const KIND_BUILT_IN = 'built_in';
    const KIND_AUTHOR = 'author';
    const KIND_SETTING = 'setting';
    const KIND_RUNTIME = 'runtime';

    const RESPONSE_SCHEMA = 'response.schema';
    const LANGUAGE_RULE = 'language.rule';
    const CHAT_AUTHOR = 'chat.author';
    const CHAT_AUTHOR_EXAMPLE = 'chat.author_example';
    const CHAT_MEDIA = 'chat.media';
    const CHAT_SUPPRESS_SUGGESTIONS = 'chat.suppress_suggestions';
    const CHAT_FORM_MODE = 'chat.form_mode';
    const CHAT_FLOATING_MODE = 'chat.floating_mode';
    const CHAT_STRICT_MODE = 'chat.strict_mode';
    const CHAT_HISTORY = 'chat.history';
    const INTERVIEW_PROTOCOL = 'interview.protocol';
    const INTERVIEW_AUTHOR = 'interview.author';
    const INTERVIEW_FORM_STATE = 'interview.form_state';
    const INTERVIEW_RECORD_HISTORY = 'interview.record_history';
    const INTERVIEW_LAST_COACH = 'interview.last_coach';
    const INTERVIEW_START = 'interview.start';
    const INTERVIEW_USER_MESSAGE = 'interview.user_message';
    const FEEDBACK_AUTHOR = 'feedback.author';
    const FEEDBACK_LANGUAGE = 'feedback.language';
    const FEEDBACK_SAFETY = 'feedback.safety';
    const FEEDBACK_ANSWERS = 'feedback.answers';

    /**
     * @return array{label:string, kind:string, role:string, assets:string[], settings:string[]}
     *  Unknown ids: label = id, kind = runtime, role = system, no assets/settings.
     */
    public static function describe($id)
    {
        $map = array(
            self::RESPONSE_SCHEMA => array(
                'label' => 'Response schema and safety',
                'kind' => self::KIND_BUILT_IN,
                'role' => 'system',
                'assets' => array(
                    'core.response.schema.instruction',
                    'core.response.safety_detection',
                    'core.response.progress_tracking',
                ),
                'settings' => array('danger_keywords', 'enable_progress_tracking'),
            ),
            self::LANGUAGE_RULE => array(
                'label' => 'Language rule',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array(),
                'settings' => array('llm_use_user_language'),
            ),
            self::CHAT_AUTHOR => array(
                'label' => 'Chat context',
                'kind' => self::KIND_AUTHOR,
                'role' => 'system',
                'assets' => array(),
                'settings' => array('conversation_context'),
            ),
            self::CHAT_AUTHOR_EXAMPLE => array(
                'label' => 'Example message (chat context)',
                'kind' => self::KIND_AUTHOR,
                'role' => 'user/assistant',
                'assets' => array(),
                'settings' => array('conversation_context'),
            ),
            self::CHAT_MEDIA => array(
                'label' => 'Media rendering',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.chat.media_rendering_instructions'),
                'settings' => array('enable_media_rendering'),
            ),
            self::CHAT_SUPPRESS_SUGGESTIONS => array(
                'label' => 'No quick replies',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.response.suppress_suggestions'),
                'settings' => array('enable_hint_suggestions'),
            ),
            self::CHAT_FORM_MODE => array(
                'label' => 'Form mode',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.form_mode.system'),
                'settings' => array('enable_form_mode'),
            ),
            self::CHAT_FLOATING_MODE => array(
                'label' => 'Floating chat',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.floating_mode.system'),
                'settings' => array('enable_floating_button'),
            ),
            self::CHAT_STRICT_MODE => array(
                'label' => 'Strict conversation',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.strict_conversation.enforcement'),
                'settings' => array('strict_conversation_mode'),
            ),
            self::CHAT_HISTORY => array(
                'label' => 'Conversation history',
                'kind' => self::KIND_RUNTIME,
                'role' => 'user/assistant',
                'assets' => array(),
                'settings' => array(),
            ),
            self::INTERVIEW_PROTOCOL => array(
                'label' => 'Interview protocol',
                'kind' => self::KIND_BUILT_IN,
                'role' => 'system',
                'assets' => array('core.form_interview.system'),
                'settings' => array(),
            ),
            self::INTERVIEW_AUTHOR => array(
                'label' => 'Interview context',
                'kind' => self::KIND_AUTHOR,
                'role' => 'system',
                'assets' => array(),
                'settings' => array('llm_interview_context'),
            ),
            self::INTERVIEW_FORM_STATE => array(
                'label' => 'Current form state',
                'kind' => self::KIND_RUNTIME,
                'role' => 'system',
                'assets' => array(),
                'settings' => array(),
            ),
            self::INTERVIEW_RECORD_HISTORY => array(
                'label' => 'Record history',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array(),
                'settings' => array('history_log', 'llm_interview_include_history'),
            ),
            self::INTERVIEW_LAST_COACH => array(
                'label' => 'Previous coach reply',
                'kind' => self::KIND_RUNTIME,
                'role' => 'assistant',
                'assets' => array(),
                'settings' => array(),
            ),
            self::INTERVIEW_START => array(
                'label' => 'Start instruction',
                'kind' => self::KIND_BUILT_IN,
                'role' => 'system',
                'assets' => array('core.form_interview.start_new', 'core.form_interview.start_edit'),
                'settings' => array(),
            ),
            self::INTERVIEW_USER_MESSAGE => array(
                'label' => 'Participant message',
                'kind' => self::KIND_RUNTIME,
                'role' => 'user',
                'assets' => array(),
                'settings' => array(),
            ),
            self::FEEDBACK_AUTHOR => array(
                'label' => 'Feedback prompt',
                'kind' => self::KIND_AUTHOR,
                'role' => 'system',
                'assets' => array(),
                'settings' => array('llm_context'),
            ),
            self::FEEDBACK_LANGUAGE => array(
                'label' => 'Language instruction',
                'kind' => self::KIND_SETTING,
                'role' => 'system',
                'assets' => array('core.playground.language_suffix'),
                'settings' => array('llm_use_user_language'),
            ),
            self::FEEDBACK_SAFETY => array(
                'label' => 'Safety instruction',
                'kind' => self::KIND_BUILT_IN,
                'role' => 'system',
                'assets' => array('core.danger_detection.critical_safety'),
                'settings' => array('danger_keywords'),
            ),
            self::FEEDBACK_ANSWERS => array(
                'label' => 'Form answers',
                'kind' => self::KIND_RUNTIME,
                'role' => 'user',
                'assets' => array(),
                'settings' => array(),
            ),
        );

        if (isset($map[$id])) {
            return $map[$id];
        }
        return array(
            'label' => (string)$id,
            'kind' => self::KIND_RUNTIME,
            'role' => 'system',
            'assets' => array(),
            'settings' => array(),
        );
    }

    /** The message with its layer id. */
    public static function tag(array $message, $id)
    {
        $message['_layer'] = $id;
        return $message;
    }

    /** A block that a setting or condition leaves out of this request. */
    public static function skipped($id, $reason)
    {
        return array(
            'role' => 'system',
            'content' => '',
            '_layer' => $id,
            '_skipped' => (string)$reason,
        );
    }

    /** Messages as they are sent: skipped layers dropped, "_" keys removed. */
    public static function toMessages(array $layers)
    {
        $out = array();
        foreach ($layers as $message) {
            if (!is_array($message)) {
                continue;
            }
            if (array_key_exists('_skipped', $message)) {
                continue;
            }
            $clean = array();
            foreach ($message as $key => $value) {
                if (is_string($key) && substr($key, 0, 1) === '_') {
                    continue;
                }
                $clean[$key] = $value;
            }
            $out[] = $clean;
        }
        return $out;
    }
}
?>
