<?php

// Used by smtp-starttls-regression.sh on an isolated Docker network.
$host = 'smtp.failover.invalid';
$port = 2587;
if ($argv[1] === 'client') {
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    config(['homer.provider_smtp_relays' => [$host.':'.$port => null]]);
    $addresses = $app->make(App\Notifications\ProviderDns::class)->addresses($host);
    if ($addresses !== ['11.254.253.2', '11.254.253.3']) {
        throw new RuntimeException('Unexpected SMTP test address order: '.implode(', ', $addresses));
    }

    $app->make(App\Notifications\Providers::class)->send('builtinEmail', [
        'server' => $host, 'port' => $port, 'email' => 'sender@example.invalid',
    ], (object) [
        'destination' => 'recipient@example.invalid', 'subject' => 'SMTP failover test', 'content' => 'Synthetic submission',
    ], null);
    exit(0);
}

$context = stream_context_create(['ssl' => ['local_cert' => '/certs/relay.crt', 'local_pk' => '/certs/relay.key']]);
$listener = stream_socket_server('tcp://0.0.0.0:'.$port, context: $context);
if ($listener === false) {
    throw new RuntimeException('The SMTP test relay could not bind.');
}
echo "Listening\n";
$client = stream_socket_accept($listener, 25);
if ($client === false) {
    throw new RuntimeException('The SMTP test relay did not receive a connection.');
}
stream_set_timeout($client, 10);
fwrite($client, "220 test relay\r\n");
$tls = false;
while (($line = fgets($client)) !== false) {
    $command = strtok($line, " \r\n");
    if ($command === 'EHLO') {
        fwrite($client, $tls ? "250 test relay\r\n" : "250-test relay\r\n250 STARTTLS\r\n");
    } elseif ($command === 'STARTTLS') {
        if ($argv[1] === 'reject') {
            fwrite($client, "454 TLS unavailable\r\n");
            echo "Rejected STARTTLS\n";
            exit(0);
        }
        fwrite($client, "220 Ready for TLS\r\n");
        $tls = stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
        if ($tls !== true) {
            throw new RuntimeException('The test TLS handshake failed.');
        }
    } elseif ($tls && in_array($command, ['MAIL', 'RCPT'], true)) {
        fwrite($client, "250 OK\r\n");
    } elseif ($tls && $command === 'DATA') {
        fwrite($client, "354 Finish with a dot\r\n");
        while (($line = fgets($client)) !== false && $line !== ".\r\n") {
            // Drain the synthetic message.
        }
        if ($line === false) {
            throw new RuntimeException('The client disconnected during DATA.');
        }
        fwrite($client, "250 Accepted\r\n");
        echo "Accepted message over TLS\n";
    } elseif ($command === 'QUIT') {
        fwrite($client, "221 Closing\r\n");
        exit(0);
    } else {
        throw new RuntimeException('Unexpected SMTP command: '.$command);
    }
}

throw new RuntimeException('The SMTP session closed without QUIT.');
