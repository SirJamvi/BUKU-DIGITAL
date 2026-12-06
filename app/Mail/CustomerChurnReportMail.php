<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerChurnReportMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $businessName;
    public array $analysis;
    public array $aiInsights;

    public function __construct(string $businessName, array $analysis, array $aiInsights)
    {
        $this->businessName = $businessName;
        $this->analysis = $analysis;
        $this->aiInsights = $aiInsights;
    }

    public function envelope(): Envelope
    {
        $atRiskCount = $this->analysis['summary']['total_at_risk'] ?? 0;

        return new Envelope(
            subject: "[{$this->businessName}] Laporan Mingguan Pelanggan Berisiko Berhenti ({$atRiskCount} Pelanggan)",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.reports.customer-churn',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
