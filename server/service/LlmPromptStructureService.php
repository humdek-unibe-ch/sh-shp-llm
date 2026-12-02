<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

require_once __DIR__ . '/LlmPromptCatalogService.php';
require_once __DIR__ . '/LlmPromptPlaceholderAnalyzer.php';
require_once __DIR__ . '/LlmPromptLayers.php';
require_once __DIR__ . '/LlmLanguageUtility.php';
require_once __DIR__ . '/LlmErrorReporter.php';

/**
 * Prompts hub structure view (v1.12.0): the tagged layers of the same builders that send
 * participant requests, turned into the contract of GET ?action=structure.
 *
 * Author blocks show the raw CMS template (never the interpolated text of the admin). Runtime
 * blocks are labelled, not filled. Supported styles: llmChat, llmFormLogList, llmFormRecord,
 * llmFormLog (see describe()).
 */
class LlmPromptStructureService
{
    /** Shown instead of a runtime block's content in the full template. */
    const RUNTIME_MARK = '⟨%s — filled per participant at runtime⟩';

    /** Layers that are skipped only in this empty-draft preview, not by a section setting. */
    private static $conditional_layers = array(
        LlmPromptLayers::INTERVIEW_LAST_COACH,
        LlmPromptLayers::INTERVIEW_START,
        LlmPromptLayers::INTERVIEW_USER_MESSAGE,
    );

    /** Author layer ids that carry the opened prompt's raw template. */
    private static $author_layers = array(
        LlmPromptLayers::CHAT_AUTHOR,
        LlmPromptLayers::CHAT_AUTHOR_EXAMPLE,
        LlmPromptLayers::INTERVIEW_AUTHOR,
        LlmPromptLayers::FEEDBACK_AUTHOR,
    );

    /** @var object SelfHelp services */
    private $services;

    /** @var LlmPromptCatalogService */
    private $catalog;

    /** @var LlmPromptPlaceholderAnalyzer */
    private $analyzer;

    /**
     * @param object $services
     * @param LlmPromptCatalogService|null $catalog
     * @param LlmPromptPlaceholderAnalyzer|null $analyzer
     */
    public function __construct($services, $catalog = null, $analyzer = null)
    {
        $this->services = $services;
        $this->catalog = $catalog !== null ? $catalog : new LlmPromptCatalogService($services);
        $this->analyzer = $analyzer !== null ? $analyzer : new LlmPromptPlaceholderAnalyzer($services);
    }

    /**
     * The structure of one prompt (contract §5.2), or null when the user may not see it.
     *
     * @param string $key
     * @param int $user_id
     * @return array|null
     * @throws InvalidArgumentException On a malformed key
     */
    public function describe($key, $user_id)
    {
        $prompt = $this->catalog->getPrompt($key, (int)$user_id);
        if ($prompt === null) {
            return null;
        }

        if (($prompt['sourceType'] ?? '') !== LlmPromptCatalogService::SOURCE_STYLE_FIELD) {
            return $this->unsupported($prompt, 'Only prompts of CMS sections have a structure view.');
        }

        $host_pages = isset($prompt['hostPages']) && is_array($prompt['hostPages']) ? $prompt['hostPages'] : array();
        if (!empty($prompt['orphaned']) || $host_pages === array()) {
            return $this->unsupported($prompt, 'The section is not on any page.');
        }

        $style = (string)($prompt['styleName'] ?? '');
        $slot = (string)($prompt['promptSlot'] ?? '');
        $section_id = (int)($prompt['ownerId'] ?? 0);
        $page_id = (int)$host_pages[0]['id'];

        if ($style === 'llmChat' && $slot === 'conversation_context') {
            return $this->describeChat($prompt, $section_id, $page_id, $style);
        }
        if ($style === 'llmFormLogList' && $slot === 'llm_interview_context') {
            return $this->describeInterview($prompt, $section_id, $page_id, $style);
        }
        if (($style === 'llmFormRecord' || $style === 'llmFormLog') && $slot === 'llm_context') {
            return $this->describeFeedback($prompt, $section_id, $page_id, $style);
        }
        if ($style === 'agenticChat') {
            return $this->unsupported(
                $prompt,
                'The agentic chat backend builds this prompt; it is not assembled here.'
            );
        }

        return $this->unsupported($prompt, 'No structure view for this prompt yet.');
    }

    /**
     * Turn tagged layers into the hub JSON (public for unit tests with hand-made layers).
     *
     * @param array $prompt Catalog row (needs key, content)
     * @param array $layers Tagged builder messages
     * @param object|null $model Section model for placeholder analysis
     * @param string $style
     * @param array $extra Additional non-system blocks (e.g. chat history)
     * @return array
     */
    public function render(array $prompt, array $layers, $model, $style, array $extra = array())
    {
        $json_context = $this->isJsonAuthorContext($layers);
        $author_emitted = false;
        $system_blocks = array();
        $additional = array();

        foreach ($layers as $layer) {
            if (!is_array($layer)) {
                continue;
            }
            $layer_id = isset($layer['_layer']) ? (string)$layer['_layer'] : '';
            if ($layer_id !== '' && in_array($layer_id, self::$author_layers, true)) {
                if ($author_emitted) {
                    continue;
                }
                if ($layer_id === LlmPromptLayers::CHAT_AUTHOR_EXAMPLE) {
                    // Folded into the first system author block's contentNote
                    continue;
                }
                $block = $this->blockFromLayer($layer, $prompt, $json_context);
                $author_emitted = true;
            } else {
                $block = $this->blockFromLayer($layer, $prompt, false);
            }

            if (($block['role'] ?? '') === 'system') {
                $system_blocks[] = $block;
            } else {
                $additional[] = $block;
            }
        }

        foreach ($extra as $layer) {
            if (!is_array($layer)) {
                continue;
            }
            $block = $this->blockFromLayer($layer, $prompt, false);
            if (($block['id'] ?? '') === LlmPromptLayers::CHAT_HISTORY && ($block['reason'] ?? null) === null) {
                $block['reason'] = 'The conversation so far, up to 50 messages.';
            }
            if (($block['role'] ?? '') === 'system') {
                $system_blocks[] = $block;
            } else {
                $additional[] = $block;
            }
        }

        $this->numberBlocks($system_blocks);
        $this->numberBlocks($additional);

        return array(
            'key' => $prompt['key'],
            'supported' => true,
            'unsupportedReason' => null,
            'styleName' => $style,
            'languageNote' => $this->languageNote(),
            'systemBlocks' => $system_blocks,
            'additionalMessages' => $additional,
            'fullTemplate' => $this->buildFullTemplate($system_blocks, $additional, $prompt),
            'placeholders' => $this->analyzer->analyze(
                isset($prompt['content']) ? (string)$prompt['content'] : '',
                $model,
                $style
            ),
        );
    }

    /**
     * @param array $prompt
     * @param int $section_id
     * @param int $page_id
     * @param string $style
     * @return array
     */
    protected function describeChat(array $prompt, $section_id, $page_id, $style)
    {
        try {
            require_once __DIR__ . '/../component/style/llmChat/LlmChatModel.php';
            require_once __DIR__ . '/LlmContextService.php';
            $model = LlmChatModel::createForStructure($this->services, $section_id, $page_id);
            $layers = LlmContextService::forChatModel($model, $this->services)->buildContextLayers();
        } catch (Throwable $e) {
            LlmErrorReporter::log('Prompt structure of section ' . $section_id, $e);
            return $this->unsupported(
                $prompt,
                'The structure of this prompt could not be built. See the server log.'
            );
        }

        $extra = array(
            array(
                'role' => 'user/assistant',
                '_layer' => LlmPromptLayers::CHAT_HISTORY,
            ),
        );
        return $this->render($prompt, $layers, $model, $style, $extra);
    }

    /**
     * @param array $prompt
     * @param int $section_id
     * @param int $page_id
     * @param string $style
     * @return array
     */
    protected function describeInterview(array $prompt, $section_id, $page_id, $style)
    {
        try {
            require_once __DIR__ . '/../component/style/llmFormLogList/LlmFormInterviewPreviewModel.php';
            require_once __DIR__ . '/LlmFormInterviewService.php';
            $model = LlmFormInterviewPreviewModel::createIsolated(
                $this->services,
                $section_id,
                $page_id,
                array()
            );
            $layers = (new LlmFormInterviewService($this->services))->describeStructure($model);
        } catch (Throwable $e) {
            LlmErrorReporter::log('Prompt structure of section ' . $section_id, $e);
            return $this->unsupported(
                $prompt,
                'The structure of this prompt could not be built. See the server log.'
            );
        }

        return $this->render($prompt, $layers, $model, $style);
    }

    /**
     * @param array $prompt
     * @param int $section_id
     * @param int $page_id
     * @param string $style
     * @return array
     */
    protected function describeFeedback(array $prompt, $section_id, $page_id, $style)
    {
        try {
            require_once __DIR__ . '/../component/style/llmFormRecord/LlmFormModel.php';
            require_once __DIR__ . '/LlmFormFeedbackPromptBuilder.php';
            // WP-E: no createForStructure — FormUserInputModel only reads (loads children / entry).
            $model = new LlmFormModel($this->services, $section_id, array(), $page_id, array());
            $layers = (new LlmFormFeedbackPromptBuilder($this->services))->describeStructure($model);
            $answer_keys = $model->extractContextFieldKeys();
        } catch (Throwable $e) {
            LlmErrorReporter::log('Prompt structure of section ' . $section_id, $e);
            return $this->unsupported(
                $prompt,
                'The structure of this prompt could not be built. See the server log.'
            );
        }

        return self::withAnswersNote($this->render($prompt, $layers, $model, $style), $answer_keys);
    }

    /**
     * Explain on the "Form answers" block which answers are sent. LlmFormController sends only
     * the answers of fields the feedback prompt uses as {{name}}; without any, the user message is
     * empty, which authors don't expect.
     *
     * @param array $structure render() result
     * @param string[] $answer_keys LlmFormModel::extractContextFieldKeys()
     * @return array
     */
    public static function withAnswersNote(array $structure, array $answer_keys)
    {
        $note = $answer_keys === array()
            ? 'No {{field}} placeholder in the feedback prompt, so no answers are sent: the user message is empty.'
            : 'Only the answers of the fields used as placeholders in the feedback prompt: '
                . implode(', ', $answer_keys) . '.';
        foreach ($structure['additionalMessages'] as &$block) {
            if (($block['id'] ?? '') === LlmPromptLayers::FEEDBACK_ANSWERS) {
                $block['reason'] = $note;
            }
        }
        unset($block);
        return $structure;
    }

    /**
     * @param array $layers
     * @return bool
     */
    private function isJsonAuthorContext(array $layers)
    {
        $count = 0;
        foreach ($layers as $layer) {
            if (!is_array($layer)) {
                continue;
            }
            $id = isset($layer['_layer']) ? (string)$layer['_layer'] : '';
            if ($id === LlmPromptLayers::CHAT_AUTHOR || $id === LlmPromptLayers::CHAT_AUTHOR_EXAMPLE) {
                $count++;
            }
        }
        return $count > 1;
    }

    /**
     * @param array $layer
     * @param array $prompt
     * @param bool $json_context
     * @return array PromptStructureBlock (without index yet)
     */
    private function blockFromLayer(array $layer, array $prompt, $json_context)
    {
        $layer_id = array_key_exists('_layer', $layer) ? (string)$layer['_layer'] : '';
        $unlabelled = ($layer_id === '');

        if ($unlabelled) {
            $info = array(
                'label' => 'Unlabelled block',
                'kind' => LlmPromptLayers::KIND_RUNTIME,
                'role' => isset($layer['role']) ? (string)$layer['role'] : 'system',
                'assets' => array(),
                'settings' => array(),
            );
        } else {
            $info = LlmPromptLayers::describe($layer_id);
        }

        $skipped_reason = array_key_exists('_skipped', $layer) ? (string)$layer['_skipped'] : null;

        // A skipped layer always carries role "system" (LlmPromptLayers::skipped()), so its real
        // role comes from describe(); otherwise the message role wins.
        $role = isset($layer['role']) ? (string)$layer['role'] : '';
        if ($role === '' || $role === 'user/assistant' || ($skipped_reason !== null && !$unlabelled)) {
            $role = (string)$info['role'];
        }
        $is_conditional_id = in_array($layer_id, self::$conditional_layers, true);

        if ($skipped_reason !== null) {
            $status = $is_conditional_id ? 'conditional' : 'skipped';
            $reason = $skipped_reason;
        } else {
            $status = 'included';
            $reason = $unlabelled ? 'Not labelled by the builder' : null;
        }

        $is_author = in_array($layer_id, self::$author_layers, true)
            && $layer_id !== LlmPromptLayers::CHAT_AUTHOR_EXAMPLE;
        $is_this_prompt = $is_author;
        $content = null;
        $content_note = null;

        if ($is_author) {
            $content = isset($prompt['content']) ? (string)$prompt['content'] : '';
            if ($json_context) {
                $content_note = 'JSON context: its system entries are joined into the system message, its user/assistant entries follow it.';
            }
        } elseif ($status === 'skipped' || $status === 'conditional') {
            $content = null;
        } elseif ($layer_id === LlmPromptLayers::INTERVIEW_FORM_STATE) {
            $content = isset($layer['content']) ? (string)$layer['content'] : '';
            $content_note = 'Example for a new, empty draft. Participants get their own values.';
        } elseif (
            $layer_id === LlmPromptLayers::INTERVIEW_USER_MESSAGE
            || $layer_id === LlmPromptLayers::INTERVIEW_LAST_COACH
            || $layer_id === LlmPromptLayers::CHAT_HISTORY
            || $layer_id === LlmPromptLayers::FEEDBACK_ANSWERS
        ) {
            $content = null;
        } elseif ($unlabelled) {
            $content = isset($layer['content']) ? (string)$layer['content'] : null;
        } else {
            // built_in / setting (and other included layers): as built
            $content = isset($layer['content']) ? (string)$layer['content'] : '';
        }

        $assets = array();
        foreach ($info['assets'] as $asset) {
            $assets[] = array(
                'assetKey' => $asset,
                'promptKey' => LlmPromptCatalogService::buildKey('system', 0, $asset, 0),
            );
        }

        return array(
            'index' => 0,
            'id' => $unlabelled ? '' : $layer_id,
            'label' => $info['label'],
            'kind' => $info['kind'],
            'role' => $role,
            'status' => $status,
            'reason' => $reason,
            'isThisPrompt' => $is_this_prompt,
            'content' => $content,
            'contentNote' => $content_note,
            'assets' => $assets,
            'settings' => $info['settings'],
        );
    }

    /**
     * @param array[] $blocks
     */
    private function numberBlocks(array &$blocks)
    {
        $i = 1;
        foreach ($blocks as &$block) {
            $block['index'] = $i++;
        }
        unset($block);
    }

    /**
     * @param array[] $system_blocks
     * @param array[] $additional
     * @param array $prompt
     * @return string
     */
    private function buildFullTemplate(array $system_blocks, array $additional, array $prompt)
    {
        $parts = array();
        foreach ($system_blocks as $block) {
            if (($block['status'] ?? '') === 'skipped' || ($block['status'] ?? '') === 'conditional') {
                continue;
            }
            if (!empty($block['isThisPrompt'])) {
                $parts[] = isset($prompt['content']) ? (string)$prompt['content'] : '';
            } elseif (($block['kind'] ?? '') === LlmPromptLayers::KIND_RUNTIME) {
                $parts[] = sprintf(self::RUNTIME_MARK, $block['label']);
            } else {
                $parts[] = (string)($block['content'] ?? '');
            }
        }

        $text = implode("\n\n", $parts);
        $text .= "\n\n--- after the system message ---\n";
        foreach ($additional as $block) {
            if (($block['status'] ?? '') === 'skipped') {
                continue;
            }
            $line = '[' . $block['role'] . '] ' . $block['label'];
            if (($block['status'] ?? '') === 'conditional') {
                $line .= ' (conditional)';
            }
            $text .= $line . "\n";
        }
        return $text;
    }

    /**
     * @return string
     */
    private function languageNote()
    {
        return sprintf(
            'The language rule is shown for your UI language (%s). Participants get it in their own language.',
            LlmLanguageUtility::getUserLanguageCode('en')
        );
    }

    /**
     * @param array $prompt
     * @param string $reason
     * @return array
     */
    protected function unsupported(array $prompt, $reason)
    {
        return array(
            'key' => $prompt['key'],
            'supported' => false,
            'unsupportedReason' => $reason,
            'styleName' => $prompt['styleName'] ?? null,
            'languageNote' => $this->languageNote(),
            'systemBlocks' => array(),
            'additionalMessages' => array(),
            'fullTemplate' => '',
            'placeholders' => array(),
        );
    }
}
?>
