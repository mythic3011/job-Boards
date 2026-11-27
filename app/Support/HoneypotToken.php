<?php

namespace App\Support;

final class HoneypotToken
{
    public static function issue(): string
    {
        $nonce = bin2hex(random_bytes(16));
        $pending = session()->get('honeypot.nonces', []);
        if (! is_array($pending)) {
            $pending = [];
        }

        $pending[$nonce] = true;
        if (count($pending) > 20) {
            $pending = array_slice($pending, -20, null, true);
        }

        session()->put('honeypot.nonces', $pending);

        return encrypt([
            't' => time(),
            'n' => $nonce,
        ]);
    }
}
