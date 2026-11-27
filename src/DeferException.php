<?php

namespace GlpiPlugin\Azurecost;

/** The cost API asked to wait longer than the time left in this execution: the step is retried later. */
final class DeferException extends \RuntimeException
{
}
