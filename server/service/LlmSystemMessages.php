<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * One system message per request (v1.12.0).
 *
 * The context builders add each instruction block (schema, safety, author
 * context, form state, language rule, ...) as its own system message, often
 * tagged with `_layer` / `_skipped` (LlmPromptLayers). merge() drops skipped
 * layers, strips every key that starts with `_`, then joins the remaining
 * system texts, in their order, into one system message at the start, so the
 * provider gets a single instruction block and no system text lands after an
 * assistant turn. Request traces still deduplicate shared texts: they are cut
 * out of a message by substring (LlmTraceBuilder::split()).
 */
class LlmSystemMessages
{
    /**
     * @param array $messages Messages with role and content (optional `_` layer tags)
     * @return array The merged system message first, then the other messages in their order
     */
    public static function merge(array $messages)
    {
        $system = array();
        $rest = array();
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            // Skipped layers are structure-only; the send path never sees them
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

            if (isset($clean['role']) && $clean['role'] === 'system'
                && isset($clean['content']) && is_string($clean['content'])
            ) {
                // Kept as sent: one system message stays byte-identical
                if (trim($clean['content']) !== '') {
                    $system[] = $clean['content'];
                }
                continue;
            }
            $rest[] = $clean;
        }
        if (empty($system)) {
            return $rest;
        }
        return array_merge(array(array('role' => 'system', 'content' => implode("\n\n", $system))), $rest);
    }
}
?>
