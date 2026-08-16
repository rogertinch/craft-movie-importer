<?php

namespace tinch\movieimporter\services;

/**
 * Turns a Yii model's getErrors() into flat "attribute: message" lines for a
 * warning or failure string.
 *
 * A trait rather than a helper class so the call sites stay `$this->…`,
 * matching how tmdb\dto\NullifiesBlankStrings already shares a small pure
 * function between two classes here. Takes and returns plain arrays, so it
 * imports nothing from craft\ and could move to either service's layer.
 */
trait FlattensModelErrors
{
    /**
     * @return list<string>
     */
    private function flattenErrors(array $errors): array
    {
        $flat = [];

        foreach ($errors as $attribute => $messages) {
            foreach ((array)$messages as $message) {
                $flat[] = "{$attribute}: {$message}";
            }
        }

        return $flat;
    }
}
