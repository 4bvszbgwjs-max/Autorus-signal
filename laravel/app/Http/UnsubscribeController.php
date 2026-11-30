<?php

namespace App\Http;

use App\Notifications\Resource;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class UnsubscribeController
{
    public function __invoke(Request $request, string $recipient): Response
    {
        $id = filter_var($recipient, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $query = Resource::Recipient->query()->where('id', $id);
        if ($request->isMethod('POST')) {
            abort_if(! $query->update(['isSubscribe' => false, 'updatedAt' => now()]), 404);
        } else {
            abort_unless($query->exists(), 404);
        }

        return response()->view('unsubscribe', ['confirmed' => $request->isMethod('POST')], headers: [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
