<?php

namespace EasyAI\LaravelAI\Exceptions;

/** A spend limit in config('ai.budget') is reached and no fallback provider is set. */
class BudgetExceededException extends AIException
{
}
