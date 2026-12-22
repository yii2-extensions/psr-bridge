<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use yii\base\Application;

/**
 * Restores the language, source language and time zone an application had before its first request.
 *
 * Yii reapplies only the keys present in the application config, so a value changed during a request would otherwise
 * survive into the next one when the config does not list it.
 */
final class LocaleBaseline
{
    /**
     * Locale state recorded by the first {@see restore()} call.
     *
     * @var array{language: string, sourceLanguage: string, timeZone: string}|null
     */
    private array|null $state = null;

    /**
     * Records the locale state of the application on the first call and restores it on each later one.
     *
     * Values set before the first call are the baseline; the configured values are applied on top when the
     * application is rebuilt.
     *
     * @param Application $application Application to read from or restore.
     */
    public function restore(Application $application): void
    {
        if ($this->state === null) {
            $this->state = [
                'language' => $application->language,
                'sourceLanguage' => $application->sourceLanguage,
                'timeZone' => $application->getTimeZone(),
            ];

            return;
        }

        $application->language = $this->state['language'];
        $application->sourceLanguage = $this->state['sourceLanguage'];

        $application->setTimeZone($this->state['timeZone']);
    }
}
