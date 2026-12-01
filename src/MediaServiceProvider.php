<?php

declare(strict_types=1);

namespace Elegantly\Media;

use Elegantly\Media\Commands\TrashPruneCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class MediaServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('laravel-media')
            ->hasConfigFile()
            ->hasMigration('create_media_table')
            ->hasMigration('create_media_conversions_table')
            ->hasMigration('migrate_state_in_media_conversions_table')
            ->hasMigration('add_state_to_media_table')
            ->hasMigration('create_media_trash_entries_table')
            ->hasCommand(TrashPruneCommand::class)
            ->hasViews();
    }
}
