-- =====================================================
-- LLM Plugin v1.12.0 - Friendly message when the LLM is unavailable (WIP)
-- =====================================================
--
-- Requires v1.11.0 (run server/db/v1.11.0.sql first).
--
-- This migration:
--   1. Adds the per-language field `llm_error_message` to the LLM settings
--      page (sh_module_llm). It is the text every participant sees when an
--      LLM request fails (timeout, connection error, provider error, no valid
--      answer, unexpected error): llmChat and its floating button, the form
--      interview, llmFormRecord / llmFormLog feedback and the agentic chat
--      (sh-shp-llm_agentic_chat v1.2.0). Technical detail stays in the log.
--      German languages get the German text, all others the English one.
--   2. Registers the memory source `llm_chat_message`: an answered llmChat
--      message runs the memory rules selected in the section's
--      `memory_rule_ids` (before, only a chat form submission did), and
--      updates the help of that field.
--   3. `floating_shortcuts_hide_delay` becomes a text field: the core number
--      field stores whole numbers only, so 0.5 seconds was saved as 0. The
--      plugin accepts 0.5 and 0,5 (0-60 seconds).
--   4. Bumps the plugin version LAST.
--
-- NOTE: fields and pages are cached - clear the SelfHelp cache
-- (Admin > Cache > clear all) after running this migration.
-- =====================================================

START TRANSACTION;

-- =====================================================
-- 1. llm_error_message on the LLM settings page
-- =====================================================
INSERT IGNORE INTO `fields` (`id`, `name`, `id_type`, `display`)
VALUES (NULL, 'llm_error_message', get_field_type_id('text'), '1');

SET @id_page_llm_config = (SELECT id FROM pages WHERE keyword = 'sh_module_llm');

INSERT IGNORE INTO `pageType_fields` (`id_pageType`, `id_fields`, `default_value`, `help`) VALUES
((SELECT id FROM pageType WHERE `name` = 'sh_module_llm'), get_field_id('llm_error_message'), '', 'Message shown to participants when the LLM is unavailable, per language.');

INSERT IGNORE INTO `pages_fields` (`id_pages`, `id_fields`, `default_value`, `help`) VALUES
(@id_page_llm_config, get_field_id('llm_error_message'), '', 'Message shown to participants when the LLM is unavailable.');

INSERT IGNORE INTO `pages_fields_translation` (`id_pages`, `id_fields`, `id_languages`, `content`)
SELECT @id_page_llm_config, get_field_id('llm_error_message'), l.id,
       CASE WHEN l.locale LIKE 'de%'
            THEN 'Ups, da lief etwas schief. Versuche es später nochmal.'
            ELSE 'Oops, something went wrong. Please try again later.' END
FROM `languages` l
WHERE l.id > 1 AND @id_page_llm_config IS NOT NULL;

-- =====================================================
-- 2. Memory source llm_chat_message
-- =====================================================
INSERT IGNORE INTO `lookups` (`type_code`, `lookup_code`, `lookup_value`, `lookup_description`)
VALUES ('llmMemorySourceType', 'llm_chat_message', 'llmChat message', 'Triggered after an answered llmChat message, for the memory rules selected in the section (memory_rule_ids)');

UPDATE `styles_fields`
SET `help` = 'Memory rules to run in the background (a scheduled job, listed under Scheduled Jobs) after every answered chat message, with that exchange (the participant''s message and the answer), and when a chat form is submitted while data saving is OFF. Leave empty to disable. With data saving ON, a chat form submission runs a form action with job type `llm_memory_update` on the chat data table instead. Each run is one extra LLM call; write the rule so it keeps only what is worth remembering. Guests get no memory.'
WHERE `id_styles` = get_style_id('llmChat') AND `id_fields` = get_field_id('memory_rule_ids');

-- =====================================================
-- 3. floating_shortcuts_hide_delay: decimals
-- =====================================================
UPDATE `fields` SET `id_type` = get_field_type_id('text')
WHERE `name` = 'floating_shortcuts_hide_delay';

UPDATE `styles_fields`
SET `help` = 'Seconds the floating shortcut suggestions stay visible after the mouse leaves the button or the focus moves away (0-60, decimals allowed, e.g. 0.5). Default 2. 0 hides them immediately.'
WHERE `id_styles` = get_style_id('llmChat') AND `id_fields` = get_field_id('floating_shortcuts_hide_delay');

-- =====================================================
-- 4. Version bump last
-- =====================================================
UPDATE `plugins` SET version = 'v1.12.0' WHERE `name` = 'llm';

COMMIT;
