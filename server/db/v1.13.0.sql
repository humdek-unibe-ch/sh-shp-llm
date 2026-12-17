-- =====================================================
-- LLM plugin v1.13.0 - Optional script return structure (WIP)
-- Requires v1.12.0. Clear the SelfHelp cache afterwards.
-- =====================================================
--
-- Work in progress. Not released.
--
-- llm_scripts.return_structure: when 1, the script reply must match
-- response_schema and each property is saved as its own result column.
-- When 0 (default), the whole reply stays in content, as before.

START TRANSACTION;

CALL add_table_column(
    'llm_scripts',
    'return_structure',
    "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'When 1, the model reply must match response_schema and each property is saved as a result column'"
);

CALL add_table_column(
    'llm_scripts',
    'response_schema',
    "LONGTEXT NULL COMMENT 'JSON Schema for the script reply when return_structure is 1'"
);

-- Bump the plugin version LAST so a failed statement never marks this version installed.
UPDATE `plugins` SET version = 'v1.13.0' WHERE `name` = 'llm';

COMMIT;
