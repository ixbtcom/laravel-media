<?php

declare(strict_types=1);

namespace Elegantly\Media\Commands;

use Elegantly\Media\Trash\MediaTrash;
use Elegantly\Media\Trash\MediaTrashEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class TrashPruneCommand extends Command
{
    protected $signature = 'media:trash-prune {--limit=500 : Сколько записей обработать за запуск} {--dry-run : Только посчитать}';

    protected $description = 'Удаляет из корзины медиа файлы записей с истёкшим сроком хранения';

    public function handle(MediaTrash $trash): int
    {
        if (! $trash->isEnabled()) {
            $this->info('Корзина выключена: не задан media.trash.disk.');

            return self::SUCCESS;
        }

        $entry = new MediaTrashEntry;

        if (! Schema::connection($entry->getConnectionName())->hasTable($entry->getTable())) {
            $this->info("Таблицы {$entry->getTable()} нет: очищать нечего.");

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line((string) $trash->expiredCount());

            return self::SUCCESS;
        }

        $this->line((string) $trash->prune(limit: max(1, (int) $this->option('limit'))));

        return self::SUCCESS;
    }
}
