<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An add-on the member cannot book or cancel in the app, with a message meant for the
 * member and the HTTP status to answer with.
 */
class AddonBookingException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function notBookable(): self
    {
        return new self('Diese Leistung kann für deinen Vertrag gerade nicht gebucht werden.');
    }

    public static function notCancellable(): self
    {
        return new self('Diese Leistung kann in der App nicht gekündigt werden. Bitte wende dich an dein Studio.');
    }

    /**
     * The terms the member confirmed are no longer the current ones.
     */
    public static function termsChanged(): self
    {
        return new self('Die Konditionen haben sich geändert. Bitte prüfe sie und bestätige erneut.', 409);
    }
}
