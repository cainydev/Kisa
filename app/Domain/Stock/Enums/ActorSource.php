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

    public function label(): string
    {
        return match ($this) {
            self::Ui => 'UI',
            self::Mcp => 'MCP',
            self::Cli => 'CLI',
            self::Sync => 'Sync',
            self::Migration => 'Migration',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Ui => 'gray',
            self::Mcp => 'info',
            self::Cli, self::Sync => 'warning',
            self::Migration => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $source): array => [$source->value => $source->label()])->all();
    }
}
