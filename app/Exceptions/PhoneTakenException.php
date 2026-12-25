<?php

namespace App\Exceptions;

/** Thrown when saving an account would put a phone line already held by another account on it. */
class PhoneTakenException extends \RuntimeException
{
}
