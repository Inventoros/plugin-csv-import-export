<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Mail;

use Illuminate\Contracts\Queue\Factory as Queue;
use Illuminate\Mail\Mailable;

/**
 * A scheduled export, with the file attached when it is small enough.
 *
 * Sent from the export job, never queued: queueing would copy the export's
 * contents into the jobs table.
 */
final class ScheduledExportMail extends Mailable
{
    public function __construct(
        public readonly string $scheduleName,
        public readonly string $entityLabel,
        public readonly int $rows,
        public readonly ?string $filename,
        public readonly ?string $content,
        public readonly string $mimeType,
        public readonly string $historyUrl,
    ) {}

    public function queue(Queue $queue): mixed
    {
        throw new \LogicException('Scheduled export emails carry export data and must be sent, not queued.');
    }

    public function build(): self
    {
        $attached = $this->content !== null && $this->filename !== null;

        $body = '<p>'.e(__('csv-import-export::messages.mail_intro', ['name' => $this->scheduleName])).'</p>'
            .'<p>'.e(__('csv-import-export::messages.mail_rows', ['rows' => $this->rows, 'entity' => $this->entityLabel])).'</p>'
            .'<p>'.e($attached
                ? __('csv-import-export::messages.mail_attached')
                : __('csv-import-export::messages.mail_too_large')).'</p>'
            .'<p><a href="'.e($this->historyUrl).'">'.e(__('csv-import-export::messages.mail_history')).'</a></p>';

        $this->subject(__('csv-import-export::messages.mail_subject', ['name' => $this->scheduleName]))
            ->html($body);

        if ($attached) {
            $this->attachData($this->content, $this->filename, ['mime' => $this->mimeType]);
        }

        return $this;
    }
}
