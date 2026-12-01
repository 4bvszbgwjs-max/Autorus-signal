<?php

namespace App\Http;

use App\Notifications\MarketingOptOutLink;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class UnsubscribeController
{
    public function __invoke(Request $request, MarketingOptOutLink $links, string $recipient): Response
    {
        $id = filter_var($recipient, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $snapshot = $request->query('addresses');
        $addresses = $links->decode(is_string($snapshot) ? $snapshot : null);
        if ($request->isMethod('POST')) {
            $links->confirm($id, $addresses);
        }

        return response()->view('unsubscribe', ['confirmed' => $request->isMethod('POST')], headers: [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
