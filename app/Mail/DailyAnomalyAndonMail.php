<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DailyAnomalyAndonMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $businessName;
    public array $report;

    public function __construct(string $businessName, array $report)
    {
        $this->businessName = $businessName;
        $this->report = $report;
    }

    public function envelope(): Envelope
    {
        $total = (int) ($this->report['summary']['total_anomalies'] ?? 0);
        $dateLabel = $this->report['formatted_date'] ?? ($this->report['date'] ?? now()->toDateString());

        return new Envelope(
            subject: "[ANDON - {$this->businessName}] {$total} Anomali Keuangan & Shift ({$dateLabel})",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.reports.daily-anomaly-andon',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
