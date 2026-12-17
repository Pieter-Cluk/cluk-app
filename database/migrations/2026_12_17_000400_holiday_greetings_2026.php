<?php

use App\Models\AuditLog;
use App\Models\Media\Message;
use App\Services\Media\Messages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Pieter's Christmas and New Year mails (CLUK_Holiday_Emails_and_Captions_EN.docx, 17/12/2026) as two Greetings
 * drafts with their pictures. The English text is translated into Dutch, French and Spanish by the system; if the
 * translation service cannot be reached now, "Translate again" on the message does it later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        $mails = [
            'christmas' => [
                'title' => 'Christmas 2026',
                'subject' => 'Merry Christmas from all of us at CLUK',
                'body' => "Dear customers and partners,\n\nThis Christmas, we’d like to give a round of applause to the people behind the scenes. To the crews, colleagues, clients and partners who helped us get productions off the ground and bring ideas to life this year, thank you for your trust and for working with us.\n\nFrom all of us at CLUK, we wish you and your loved ones a Merry Christmas and some well-earned time together over the holidays.\n\nWarm Christmas wishes,\nPieter and the CLUK team",
            ],
            'new-year' => [
                'title' => 'New Year 2027',
                'subject' => 'Wishing you a happy and prosperous 2027 from CLUK',
                'body' => "Dear customers and partners,\n\nOn behalf of the CLUK team, I wish you a happy, healthy and prosperous 2027.\n\nWe’re looking forward to the first load-in of the year, the ideas that start at the drawing board and the people who bring them to life. Thank you for putting your trust in us throughout 2026.\n\nHere’s to a good year, with time for the people who matter and projects we can be proud of together.\n\nBest wishes,\nPieter and the CLUK team",
            ],
        ];
        $by = \App\Models\User::where('email', 'pieter@cluk.live')->value('id');
        foreach ($mails as $key => $d) {
            if (Message::kind('greeting')->where('title', $d['title'])->exists()) {
                continue;
            }
            $image = null;
            $src = database_path('data/holiday-2026/'.$key.'.jpg');
            if (is_file($src)) {
                $image = 'messages/holiday-2026-'.$key.'.jpg';
                Storage::disk('local')->put($image, (string) file_get_contents($src));
            }
            $m = Message::create(['kind' => 'greeting', 'title' => $d['title'], 'status' => 'draft', 'subject' => ['en' => $d['subject']], 'body' => ['en' => $d['body']],
                'image_path' => $image, 'created_by_id' => $by, 'sent_count' => 0]);
            try {
                Messages::translate($m);
            } catch (\Throwable $e) {
                report($e);
            }
            AuditLog::record('messages.created', $m, ['kind' => 'greeting', 'title' => $m->title, 'translated' => ! $m->fresh()->translationsOutdated()]);
        }
    }

    public function down(): void
    {
        foreach (['Christmas 2026', 'New Year 2027'] as $t) {
            if ($m = Message::kind('greeting')->where('title', $t)->where('status', 'draft')->first()) {
                Storage::disk('local')->delete((string) $m->image_path);
                $m->delete();
            }
        }
    }
};
