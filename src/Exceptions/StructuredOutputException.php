<?php

namespace EasyAI\LaravelAI\Exceptions;

/** The AI reply did not match the asked-for schema after every try. getErrors() / getLastReply() say why. */
class StructuredOutputException extends AIException
{
    public function __construct(string $message, protected array $errors = [], protected string $lastReply = '')
    {
        parent::__construct($message, '', ['errors' => $errors]);
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getLastReply(): string
    {
        return $this->lastReply;
    }
}
