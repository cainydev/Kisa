<?php

namespace App\Domain\Stock\Enums;

/**
 * Which channel posted a stock document.
 */
enum ActorSource: string
{
    case Ui = 'ui';
    case Mcp = 'mcp';
    case Cli = 'cli';
    case Sync = 'sync';
    case Migration = 'migration';
}
