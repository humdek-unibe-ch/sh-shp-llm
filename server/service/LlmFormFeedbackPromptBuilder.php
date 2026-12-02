<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

require_once __DIR__ . '/LlmPromptLayers.php';
require_once __DIR__ . '/LlmResponseService.php';
require_once __DIR__ . '/LlmSystemMessages.php';
require_once __DIR__ . '/prompt/LlmPromptAssetLoader.php';

/**
 * The prompt of an llmFormRecord / llmFormLog feedback request as tagged layers (v1.12.0): the
 * author's llm_context with the form answers, the language suffix, the critical safety text and the
 * response schema, then the form answers as the user message. LlmFormController sends
 * LlmSystemMessages::merge() of it; the Prompts hub shows the layers.
 */
class LlmFormFeedbackPromptBuilder
{
    /** @var object */
    private $services;

    /** @var LlmPromptAssetLoader */
    private $prompt_assets;

    /**
     * @param object $services SelfHelp services container
     * @param LlmPromptAssetLoader|null $prompt_assets Optional asset loader (tests)
     */
    public function __construct($services, $prompt_assets = null)
    {
        $this->services = $services;
        $this->prompt_assets = $prompt_assets !== null ? $prompt_assets : new LlmPromptAssetLoader();
    }

    /**
     * @param object $model LlmFormModel
     * @param string $interpolated_context Author text with the answers filled in (the controller's
     *  interpolateContext() result — keep that logic in the controller, do not copy it)
     * @param string $user_prompt
     * @param LlmDangerDetectionService $danger_service
     * @return array Tagged layers in send order (schema first)
     */
    public function buildLayers($model, $interpolated_context, $user_prompt, $danger_service)
    {
        $layers = array(
            LlmPromptLayers::tag(
                array('role' => 'system', 'content' => $interpolated_context),
                LlmPromptLayers::FEEDBACK_AUTHOR
            ),
        );

        $language = $model->getUserLanguage();
        if (!empty($language) && $model->useUserLanguage()) {
            $suffix = $this->prompt_assets->load('core.playground.language_suffix');
            $layers[] = LlmPromptLayers::tag(
                array(
                    'role' => 'system',
                    'content' => strtr($suffix, array('{{language_code}}' => $language)),
                ),
                LlmPromptLayers::FEEDBACK_LANGUAGE
            );
        } else {
            $layers[] = LlmPromptLayers::skipped(
                LlmPromptLayers::FEEDBACK_LANGUAGE,
                'Off: llm_use_user_language is unchecked or the language is unknown.'
            );
        }

        $safety = $danger_service->getCriticalSafetyContext();
        if ($safety) {
            $layers[] = LlmPromptLayers::tag(
                array('role' => 'system', 'content' => $safety),
                LlmPromptLayers::FEEDBACK_SAFETY
            );
        } else {
            $layers[] = LlmPromptLayers::skipped(
                LlmPromptLayers::FEEDBACK_SAFETY,
                'No danger keywords configured.'
            );
        }

        $layers[] = LlmPromptLayers::tag(
            array('role' => 'user', 'content' => $user_prompt),
            LlmPromptLayers::FEEDBACK_ANSWERS
        );

        $response_service = new LlmResponseService(null, $this->services);
        return $response_service->buildResponseContext(
            $layers,
            false,
            array(),
            array('enabled' => true, 'keywords' => $danger_service->getKeywords())
        );
    }

    /**
     * The layers of a section's feedback prompt for the Prompts hub: no form answers (placeholder
     * user message), the raw context as author text. No LLM call, no write.
     *
     * @param object $model LlmFormModel
     * @return array Tagged layers in send order
     */
    public function describeStructure($model)
    {
        require_once __DIR__ . '/LlmDangerDetectionService.php';
        $raw = strip_tags((string)$model->getLlmContext());
        $danger_service = new LlmDangerDetectionService($this->services, $model);
        return $this->buildLayers($model, $raw, '⟨form answers⟩', $danger_service);
    }

    /**
     * The one system text of these layers (for the controller's logging).
     * Joins non-skipped system layers except RESPONSE_SCHEMA with "\n\n" — must equal today's
     * $system_prompt before the schema was prepended.
     *
     * @param array $layers
     * @return string
     */
    public static function systemText(array $layers)
    {
        $parts = array();
        foreach ($layers as $message) {
            if (!is_array($message)) {
                continue;
            }
            if (array_key_exists('_skipped', $message)) {
                continue;
            }
            if (!isset($message['role']) || $message['role'] !== 'system') {
                continue;
            }
            if (isset($message['_layer']) && $message['_layer'] === LlmPromptLayers::RESPONSE_SCHEMA) {
                continue;
            }
            if (!isset($message['content']) || !is_string($message['content'])) {
                continue;
            }
            // An empty author text is kept, as the pre-v1.12.0 concatenation did, so the logged
            // text stays unchanged. merge() drops it from the sent request: with an empty
            // llm_context the request no longer starts the author part with two blank lines.
            $parts[] = $message['content'];
        }
        return implode("\n\n", $parts);
    }
}
?>
