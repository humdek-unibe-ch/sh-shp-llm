<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/. */

/**
 * LLM Language Utility Class
 *
 * Shared utilities for internationalization and language-specific operations
 * across LLM services. Contains common language processing functions to
 * eliminate code duplication.
 */
class LlmLanguageUtility
{
    /**
     * Supported languages mapping
     */
    private static $supportedLanguages = [
        'en' => 'English',
        'de' => 'Deutsch',
        'fr' => 'Français',
        'es' => 'Español',
        'it' => 'Italiano',
        'pt' => 'Português',
        'nl' => 'Nederlands'
    ];

    /**
     * Check if language is supported
     *
     * @param string $languageCode Language code
     * @return bool True if supported
     */
    public static function isLanguageSupported($languageCode)
    {
        return isset(self::$supportedLanguages[$languageCode]);
    }

    /**
     * Get language name from code
     *
     * @param string $languageCode Language code
     * @return string Language name
     */
    public static function getLanguageName($languageCode)
    {
        return self::$supportedLanguages[$languageCode] ?? $languageCode;
    }

    /**
     * Generate language instruction for AI
     *
     * @param string $languageCode Language code
     * @return string Language instruction
     */
    public static function generateLanguageInstruction($languageCode)
    {
        $languageNames = [
            'en' => 'English',
            'de' => 'German (Deutsch)',
            'fr' => 'French (Français)',
            'es' => 'Spanish (Español)',
            'it' => 'Italian (Italiano)',
            'pt' => 'Portuguese (Português)',
            'nl' => 'Dutch (Nederlands)'
        ];

        $languageName = $languageNames[$languageCode] ?? $languageCode;

        $instructions = [
            'en' => "Respond in English. Use proper English grammar and vocabulary.",
            'de' => "Antworte auf Deutsch. Verwende korrekte deutsche Grammatik und Wortschatz.",
            'fr' => "Répondez en français. Utilisez une grammaire et un vocabulaire français corrects.",
            'es' => "Responde en español. Usa gramática y vocabulario español correctos.",
            'it' => "Rispondi in italiano. Usa grammatica e vocabolario italiano corretti.",
            'pt' => "Responda em português. Use gramática e vocabulário português corretos.",
            'nl' => "Reageer in het Nederlands. Gebruik correcte Nederlandse grammatica en woordenschat."
        ];

        return $instructions[$languageCode] ?? "Respond in {$languageName}.";
    }

    /**
     * Language rule of a prompt (v1.12.0). It only decides WHICH language the
     * model writes in: the context's rules on spelling, tone, form of address
     * and style still apply. The earlier rule "overrides any other instruction",
     * so it also beat an author's "write ss, not ß". A Swiss session locale
     * (de-CH) asks for Swiss Standard German spelling.
     *
     * @param string $languageCode 2-letter code
     * @param string $output What must be written in that language, e.g. "all responses"
     * @return string
     */
    public static function buildLanguageRule($languageCode, $output)
    {
        $name = self::getLanguageName($languageCode);
        $locale = strtolower(str_replace('_', '-', (string)($_SESSION['user_language_locale'] ?? '')));
        $instruction = ($languageCode === 'de' && $locale === 'de-ch')
            ? 'Antworte auf Deutsch in Schweizer Hochdeutsch (kein Dialekt): schreibe immer "ss", nie "ß" (z. B. "gross", "Strasse", "heisst").'
            : self::generateLanguageInstruction($languageCode);
        return 'LANGUAGE RULE: ' . $instruction
            . " Write {$output} in {$name}, even when the context, field or option labels or earlier messages"
            . ' are in another language or ask for another language, unless the user explicitly asks to switch.'
            . " This rule only decides the language: follow the context's instructions on spelling, tone,"
            . ' form of address and style.';
    }

    /**
     * Get all supported languages
     *
     * @return array Array of language codes and names
     */
    public static function getSupportedLanguages()
    {
        return self::$supportedLanguages;
    }

    /**
     * Extract user language code from session locale.
     * 
     * Reads $_SESSION['user_language_locale'] (e.g., "de-CH", "en-GB")
     * and returns the 2-letter language code if supported.
     *
     * @param string $fallback Fallback language code (default: 'en')
     * @return string 2-letter language code
     */
    public static function getUserLanguageCode($fallback = 'en')
    {
        $locale = $_SESSION['user_language_locale'] ?? ($fallback . '-XX');
        $lang = substr($locale, 0, 2);
        return self::isLanguageSupported($lang) ? $lang : $fallback;
    }

    /**
     * Field name patterns that indicate a topic ID field.
     */
    private static $topicIdFieldPatterns = [
        'topic_id', 'topic_confirmation_id', 'thema_id'
    ];

    /**
     * Field name patterns that indicate an understanding/confirmation field.
     */
    private static $understandingFieldPatterns = [
        'confirmation', 'understanding', 'verstanden', 'verstehe',
        'verständnis', 'comprehension', 'knowledge', 'wissen'
    ];

    /**
     * Values that indicate strong confirmation of understanding (multilingual).
     */
    private static $strongConfirmationValues = [
        'yes', 'ja', 'oui', 'sí', 'si', 'yes_understand', 'ja_verstehe',
        'understand', 'verstehe', 'verstanden', 'very_well', 'sehr_gut',
        'excellent', 'ausgezeichnet', 'gut', 'good', 'well', 'completely',
        'vollständig', 'completely_understand', 'i_understand', 'ich_verstehe',
        'clear', 'klar'
    ];

    /**
     * @return string[]
     */
    public static function getTopicIdFieldPatterns()
    {
        return self::$topicIdFieldPatterns;
    }

    /**
     * @return string[]
     */
    public static function getUnderstandingFieldPatterns()
    {
        return self::$understandingFieldPatterns;
    }

    /**
     * @return string[]
     */
    public static function getStrongConfirmationValues()
    {
        return self::$strongConfirmationValues;
    }

    /**
     * Get language-specific confirmation prompts
     *
     * @param string $language Language code (en, de, fr, es, it, etc.)
     * @return array Prompts array with 'question', 'yes', 'partial', 'no' keys
     */
    public static function getConfirmationPrompts($language)
    {
        $prompts = [
            'en' => [
                'question' => 'Do you feel you understand this topic well enough to continue?',
                'yes' => 'Yes, I understand this topic',
                'partial' => 'I need more explanation',
                'no' => 'Please explain again from the beginning'
            ],
            'de' => [
                'question' => 'Hast du das Gefühl, dass du dieses Thema gut genug verstehst, um fortzufahren?',
                'yes' => 'Ja, ich verstehe dieses Thema',
                'partial' => 'Ich brauche mehr Erklärung',
                'no' => 'Bitte erkläre es noch einmal von Anfang an'
            ],
            'fr' => [
                'question' => 'Pensez-vous comprendre suffisamment ce sujet pour continuer?',
                'yes' => 'Oui, je comprends ce sujet',
                'partial' => 'J\'ai besoin de plus d\'explications',
                'no' => 'Veuillez expliquer à nouveau depuis le début'
            ],
            'es' => [
                'question' => '¿Sientes que entiendes este tema lo suficiente para continuar?',
                'yes' => 'Sí, entiendo este tema',
                'partial' => 'Necesito más explicación',
                'no' => 'Por favor explica de nuevo desde el principio'
            ],
            'it' => [
                'question' => 'Senti di capire abbastanza questo argomento per continuare?',
                'yes' => 'Sì, capisco questo argomento',
                'partial' => 'Ho bisogno di più spiegazioni',
                'no' => 'Per favore spiega di nuovo dall\'inizio'
            ],
            'pt' => [
                'question' => 'Você sente que entende este tópico o suficiente para continuar?',
                'yes' => 'Sim, eu entendo este tópico',
                'partial' => 'Preciso de mais explicação',
                'no' => 'Por favor, explique novamente desde o início'
            ],
            'nl' => [
                'question' => 'Heb je het gevoel dat je dit onderwerp goed genoeg begrijpt om door te gaan?',
                'yes' => 'Ja, ik begrijp dit onderwerp',
                'partial' => 'Ik heb meer uitleg nodig',
                'no' => 'Leg het alsjeblieft opnieuw uit vanaf het begin'
            ]
        ];

        return $prompts[$language] ?? $prompts['en'];
    }
}
?>
