<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * JSON return structure for LLM scripts.
 *
 * Checks the author schema, validates a model reply against that schema,
 * and flattens the object into result-table columns. This is not the chat
 * response schema.
 */
class LlmScriptStructure
{
    /** Result columns that a schema property must not replace. */
    const RESERVED_COLUMNS = array(
        'content',
        'model',
        'tokens_used',
        'execution_time_ms',
        'raw_response',
        'logged_message_id',
        'image_count',
        'id_users',
        'linked_record_id',
    );

    /**
     * @param bool $enabled
     * @param string|null $schema_json
     * @return array{ok:bool,error:string,schema:array|null}
     */
    public static function validateAuthorSchema($enabled, $schema_json)
    {
        if (!$enabled) {
            return array('ok' => true, 'error' => '', 'schema' => null);
        }

        $schema_json = is_string($schema_json) ? trim($schema_json) : '';
        if ($schema_json === '') {
            return array('ok' => false, 'error' => 'Response schema is required when Return structure is on.', 'schema' => null);
        }

        $schema = json_decode($schema_json, true);
        if (!is_array($schema) || ($schema !== array() && self::isList($schema))) {
            return array('ok' => false, 'error' => 'Response schema must be a JSON object.', 'schema' => null);
        }

        if (isset($schema['type']) && $schema['type'] !== 'object') {
            return array('ok' => false, 'error' => 'Response schema type must be object.', 'schema' => null);
        }

        if (!isset($schema['properties']) || !is_array($schema['properties']) || self::isList($schema['properties']) || $schema['properties'] === array()) {
            return array('ok' => false, 'error' => 'Response schema must define object properties.', 'schema' => null);
        }

        $name_error = self::validatePropertyNames($schema['properties'], '');
        if ($name_error !== '') {
            return array('ok' => false, 'error' => $name_error, 'schema' => null);
        }

        if (isset($schema['required'])) {
            if (!is_array($schema['required']) || !self::isList($schema['required'])) {
                return array('ok' => false, 'error' => 'Response schema required must be a list of property names.', 'schema' => null);
            }
            foreach ($schema['required'] as $required_name) {
                if (!is_string($required_name) || !array_key_exists($required_name, $schema['properties'])) {
                    return array('ok' => false, 'error' => 'Response schema required names must match properties.', 'schema' => null);
                }
            }
        }

        return array('ok' => true, 'error' => '', 'schema' => $schema);
    }

    /**
     * Instruction appended to the script prompt when return structure is on.
     *
     * @param string $schema_json
     * @return string
     */
    public static function promptInstruction($schema_json)
    {
        return "Return only one JSON object that matches this JSON Schema. Do not add markdown or any text outside the JSON.\n\n"
            . $schema_json;
    }

    /**
     * @param string $reply
     * @param array $schema
     * @return array{ok:bool,errors:array,data:array|null}
     */
    public static function parseAndValidate($reply, array $schema)
    {
        $json = self::unwrapJson($reply);
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== array() && self::isList($data))) {
            return array('ok' => false, 'errors' => array('The reply is not a JSON object.'), 'data' => null);
        }

        $errors = self::validateValue($data, $schema, 'reply');
        if ($errors) {
            return array('ok' => false, 'errors' => $errors, 'data' => null);
        }

        return array('ok' => true, 'errors' => array(), 'data' => $data);
    }

    /**
     * Flatten one object level. Nested objects become parent_child columns.
     * Deeper objects, arrays, numbers and booleans are stored as text.
     *
     * @param array $data
     * @return array
     */
    public static function flatten(array $data)
    {
        $columns = array();
        foreach ($data as $key => $value) {
            if (is_array($value) && !self::isList($value)) {
                foreach ($value as $child_key => $child_value) {
                    $columns[$key . '_' . $child_key] = self::cellText($child_value);
                }
                continue;
            }
            $columns[$key] = self::cellText($value);
        }
        return $columns;
    }

    /**
     * @param string $reply
     * @return string
     */
    public static function unwrapJson($reply)
    {
        $text = trim((string)$reply);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $match)) {
            return trim($match[1]);
        }
        return $text;
    }

    /**
     * @param array $columns
     * @return string Empty when every column name is safe.
     */
    public static function flattenedColumnError(array $columns)
    {
        foreach ($columns as $name => $unused) {
            if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                return 'Result column name is not allowed: ' . $name;
            }
            if (in_array($name, self::RESERVED_COLUMNS, true)) {
                return 'Result column name is reserved: ' . $name;
            }
        }
        return '';
    }

    /**
     * @param mixed $value
     * @return string
     */
    public static function cellText($value)
    {
        if (is_array($value)) {
            return json_encode($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return '';
        }
        return (string)$value;
    }

    /**
     * Call the model until the reply matches the schema, or the attempts are used.
     *
     * @param callable $caller function(array $messages): array|false
     * @param array $messages
     * @param array $schema
     * @param int $max_attempts
     * @return array{ok:bool,response:array|null,data:array|null,errors:array,attempts:int}
     */
    public static function callUntilValid($caller, array $messages, array $schema, $max_attempts)
    {
        $max_attempts = max(1, (int)$max_attempts);
        $errors = array();
        $response = null;

        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            $response = call_user_func($caller, $messages);
            if (!$response || !isset($response['content'])) {
                $errors = array('LLM API call failed or returned empty response');
            } else {
                $parsed = self::parseAndValidate($response['content'], $schema);
                if ($parsed['ok']) {
                    return array(
                        'ok' => true,
                        'response' => $response,
                        'data' => $parsed['data'],
                        'errors' => array(),
                        'attempts' => $attempt,
                    );
                }
                $errors = $parsed['errors'];
            }

            if ($attempt < $max_attempts) {
                $messages[] = array(
                    'role' => 'assistant',
                    'content' => is_array($response) && isset($response['content']) ? (string)$response['content'] : '',
                );
                $messages[] = array(
                    'role' => 'user',
                    'content' => "Your previous reply did not match the required JSON Schema.\nErrors:\n- "
                        . implode("\n- ", $errors)
                        . "\nReturn only one JSON object that matches the schema.",
                );
            }
        }

        return array(
            'ok' => false,
            'response' => is_array($response) ? $response : null,
            'data' => null,
            'errors' => $errors,
            'attempts' => $max_attempts,
        );
    }

    /**
     * @param array $properties
     * @param string $parent
     * @return string
     */
    private static function validatePropertyNames(array $properties, $parent)
    {
        foreach ($properties as $name => $definition) {
            if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                return 'Schema property names must start with a letter or underscore and contain only letters, numbers and underscores.';
            }
            $column = $parent === '' ? $name : $parent . '_' . $name;
            if (in_array($column, self::RESERVED_COLUMNS, true) || in_array($name, self::RESERVED_COLUMNS, true)) {
                return 'Schema property name is reserved: ' . $column;
            }
            if (!is_array($definition) || self::isList($definition)) {
                return 'Schema property ' . $column . ' must be an object.';
            }
            if (isset($definition['type']) && !in_array($definition['type'], array('string', 'number', 'integer', 'boolean', 'object', 'array'), true)) {
                return 'Schema property ' . $column . ' has an unsupported type.';
            }
            if (isset($definition['enum']) && (!is_array($definition['enum']) || !self::isList($definition['enum']) || $definition['enum'] === array())) {
                return 'Schema property ' . $column . ' enum must be a non-empty list.';
            }
            if (isset($definition['properties'])) {
                if ($parent !== '') {
                    return 'Schema property ' . $column . ' cannot nest properties more than one level. Deeper values are stored as JSON text.';
                }
                if (!is_array($definition['properties']) || self::isList($definition['properties'])) {
                    return 'Schema property ' . $column . ' properties must be an object.';
                }
                $nested_error = self::validatePropertyNames($definition['properties'], $name);
                if ($nested_error !== '') {
                    return $nested_error;
                }
            }
            if (isset($definition['required'])) {
                if (!is_array($definition['required']) || !self::isList($definition['required'])) {
                    return 'Schema property ' . $column . ' required must be a list.';
                }
                $nested_properties = isset($definition['properties']) && is_array($definition['properties']) ? $definition['properties'] : array();
                foreach ($definition['required'] as $required_name) {
                    if (!is_string($required_name) || !array_key_exists($required_name, $nested_properties)) {
                        return 'Schema property ' . $column . ' required names must match its properties.';
                    }
                }
            }
        }
        return '';
    }

    /**
     * @param mixed $value
     * @param array $schema
     * @param string $path
     * @return array
     */
    private static function validateValue($value, array $schema, $path)
    {
        $errors = array();
        $type = isset($schema['type']) ? $schema['type'] : null;

        if ($type !== null && !self::valueMatchesType($value, $type)) {
            $errors[] = $path . ' must be ' . $type . '.';
            return $errors;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errors[] = $path . ' must be one of the allowed values.';
        }

        if ($type === 'object' || isset($schema['properties'])) {
            if (!is_array($value) || ($value !== array() && self::isList($value))) {
                $errors[] = $path . ' must be an object.';
                return $errors;
            }
            $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : array();
            $required = isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : array();
            foreach ($required as $required_name) {
                if (!array_key_exists($required_name, $value)) {
                    $errors[] = $path . ' is missing ' . $required_name . '.';
                }
            }
            if (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] === false) {
                foreach ($value as $key => $unused) {
                    if (!array_key_exists($key, $properties)) {
                        $errors[] = $path . ' has an unexpected property ' . $key . '.';
                    }
                }
            }
            foreach ($properties as $name => $definition) {
                if (!array_key_exists($name, $value) || !is_array($definition)) {
                    continue;
                }
                $errors = array_merge($errors, self::validateValue($value[$name], $definition, $path . '.' . $name));
            }
        }

        if ($type === 'array' && isset($schema['items']) && is_array($schema['items']) && is_array($value)) {
            foreach ($value as $index => $item) {
                $errors = array_merge($errors, self::validateValue($item, $schema['items'], $path . '[' . $index . ']'));
            }
        }

        return $errors;
    }

    /**
     * @param mixed $value
     * @param string $type
     * @return bool
     */
    private static function valueMatchesType($value, $type)
    {
        if ($type === 'string') {
            return is_string($value);
        }
        if ($type === 'number') {
            return is_int($value) || is_float($value);
        }
        if ($type === 'integer') {
            return is_int($value);
        }
        if ($type === 'boolean') {
            return is_bool($value);
        }
        if ($type === 'object') {
            return is_array($value) && ($value === array() || !self::isList($value));
        }
        if ($type === 'array') {
            return is_array($value) && ($value === array() || self::isList($value));
        }
        return true;
    }

    /**
     * @param array $value
     * @return bool
     */
    private static function isList(array $value)
    {
        if ($value === array()) {
            return true;
        }
        return array_keys($value) === range(0, count($value) - 1);
    }
}
