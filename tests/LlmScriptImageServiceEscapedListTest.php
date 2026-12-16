<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * A SurveyJS file list that reaches an LLM script through a CMS form field
 * ({{fotos_all}} in a hidden textarea) has been through core's
 * PageDb::replace_calced_values(), which runs addslashes on the JSON:
 * [{\"name\":...}]. LlmScriptImageService must still find the images in it.
 *
 * Runs the real PageDb interpolation and the real image service; no database.
 * Run: php tests/LlmScriptImageServiceEscapedListTest.php
 */

ob_start(); // core files end with stray newlines after their closing tags
require_once dirname(__DIR__, 4) . '/server/service/PageDb.php';
ob_end_clean();
require_once __DIR__ . '/../server/service/LlmScriptImageService.php';

class EscapedListCoreDb extends PageDb
{
    public function __construct() {} // no MySQL, no APCu
}

$failures = 0;
function check($label, $ok)
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

$files = array(
    array('name' => 'Chänzeli\'s Weg.jpeg', 'type' => 'image/jpeg',
        'content' => '?file_path=upload/SVJS_x/RJS_a/code/fotos_tour/[SVJS_x][RJS_a][code][fotos_tour]a.jpeg'),
    array('name' => 'map.png', 'type' => 'image/png',
        'content' => '?file_path=upload/SVJS_x/RJS_a/code/swisstopo_screenshot/[SVJS_x][RJS_a][code][swisstopo_screenshot]map.png'),
);

$db = new EscapedListCoreDb();
$escaped = $db->replace_calced_values('{{fotos_all}}', array('fotos_all' => $files));
check('core interpolation escapes the JSON (precondition)', strpos($escaped, '[{\\"name\\"') === 0);

$service = new LlmScriptImageService(12);
$extract = new ReflectionMethod('LlmScriptImageService', 'extractImageCandidates');

$candidates = $extract->invoke($service, $escaped);
check('escaped list: 2 candidates', count($candidates) === 2);
check('escaped list: path of the first file', ($candidates[0]['path'] ?? '') === 'upload/SVJS_x/RJS_a/code/fotos_tour/[SVJS_x][RJS_a][code][fotos_tour]a.jpeg');
check('escaped list: name with apostrophe restored', ($candidates[0]['original_name'] ?? '') === 'Chänzeli\'s Weg.jpeg');
check('escaped list: mime of the second file', ($candidates[1]['mime'] ?? '') === 'image/png');

$plain = $extract->invoke($service, json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
check('plain JSON list still works', count($plain) === 2 && $plain[1]['path'] === $candidates[1]['path']);

echo $failures === 0 ? "OK\n" : "{$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
