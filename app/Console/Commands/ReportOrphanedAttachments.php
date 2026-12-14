<?php

namespace App\Console\Commands;

use App\Models\SupplyAttachment;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Supply attachments whose file is gone from the disk. Before the
 * attachments volume, every container rebuild deleted the files and kept
 * their rows (docs/review/03-roadmap.md, S.1 query 5 and S.3). Read-only:
 * it only reports, and exits non-zero when it finds any, so a script or a
 * deploy can check it. It scans every association on purpose, so it reads
 * them inside TenantContext::bypass() (step 10.2).
 */
class ReportOrphanedAttachments extends Command
{
    protected $signature = 'attachments:orphans';

    protected $description = 'List supply attachments whose file is missing from the disk';

    public function handle(): int
    {
        $disk = Storage::disk(SupplyAttachment::DISK);
        $total = 0;
        $orphans = [];

        app(TenantContext::class)->bypass(function () use ($disk, &$total, &$orphans) {
            SupplyAttachment::query()->lazyById()->each(function (SupplyAttachment $attachment) use ($disk, &$total, &$orphans) {
                $total++;

                if (! $disk->exists($attachment->path)) {
                    $orphans[] = [
                        $attachment->id,
                        $attachment->tenant_id,
                        $attachment->supply_id,
                        $attachment->name,
                        $attachment->path,
                        $attachment->created_at?->toDateTimeString(),
                    ];
                }
            });
        });

        if ($orphans === []) {
            $this->info("All {$total} attachment files are present.");

            return self::SUCCESS;
        }

        $this->error(count($orphans)." of {$total} attachments have no file:");
        $this->table(['id', 'tenant', 'supply', 'name', 'path', 'uploaded'], $orphans);

        return self::FAILURE;
    }
}
