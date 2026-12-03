<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class TenantProUpdateMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectLine,
        public string $preheader,
        public string $title,
        public array $introLines = [],
        public array $details = [],
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
        public ?string $footerText = null,
        public ?string $eyebrow = null,
        public ?string $highlightLabel = null,
        public ?string $highlightValue = null,
        public ?array $document = null,
        public ?string $threadId = null,
    ) {
    }

    /**
     * Emails that share a thread id reference the same virtual root message, so
     * mail clients group them (together with an identical subject) into one
     * conversation instead of separate emails.
     */
    public function headers(): Headers
    {
        if (! $this->threadId) {
            return new Headers();
        }

        return new Headers(
            references: [$this->threadId],
            text: ['In-Reply-To' => '<'.$this->threadId.'>'],
        );
    }

    public function build(): self
    {
        return $this
            ->subject($this->subjectLine)
            ->view('emails.tenant-pro-update')
            ->with([
                'subjectLine' => $this->subjectLine,
                'preheader' => $this->preheader,
                'title' => $this->title,
                'introLines' => $this->introLines,
                'details' => $this->details,
                'actionLabel' => $this->actionLabel,
                'actionUrl' => $this->actionUrl,
                'footerText' => $this->footerText,
                'eyebrow' => $this->eyebrow,
                'highlightLabel' => $this->highlightLabel,
                'highlightValue' => $this->highlightValue,
                'document' => $this->document,
            ]);
    }
}
