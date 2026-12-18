<?php

namespace App\Http\Controllers;

use App\Services\Mail\DmarcReports;
use Illuminate\View\View;

/** Management › Mail health: what the DMARC reports say about mail sent as cluk.live. */
class MailHealthController extends Controller
{
    public function __invoke(): View
    {
        return view('management.mail', ['s' => DmarcReports::summary()]);
    }
}
