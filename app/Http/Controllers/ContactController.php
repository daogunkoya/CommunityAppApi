<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class ContactController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:254',
            'category' => 'required|in:general,support,bug,privacy,legal,partnership,other',
            'subject' => 'required|string|max:200',
            'message' => 'required|string|max:10000',
        ]);

        try {
            // Success means the configured mail transport accepted the message, not inbox delivery.
            Mail::raw("From: {$data['name']}\nCategory: {$data['category']}\n\n{$data['message']}", function ($mail) use ($data) {
                $mail->to(config('mail.support_address', 'support@matchgrinder.com'))
                    ->replyTo($data['email'], $data['name'])
                    ->subject('MatchGrinder support: '.$data['subject']);
            });
        } catch (\Throwable $error) {
            report($error);
            return response()->json(['message' => 'Your message could not be sent. Please try again or email support@matchgrinder.com.'], 503);
        }

        return response()->json(['message' => 'Your message has been sent to our support team.']);
    }
}
