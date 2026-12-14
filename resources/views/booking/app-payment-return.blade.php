<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>StorageKeys payment</title>
    <style>
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #f5f6f8; color: #1f2937; }
        main { max-width: 420px; margin: 18vh auto 0; padding: 32px 24px; background: #fff; border-radius: 12px; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        h1 { font-size: 20px; margin: 0 0 8px; }
        p { font-size: 15px; line-height: 1.5; margin: 0 0 24px; color: #4b5563; }
        a.button { display: inline-block; padding: 12px 24px; border-radius: 8px; background: #111827; color: #fff; text-decoration: none; font-weight: 600; }
    </style>
</head>
<body>
<main>
    @if ($status === 'paid')
        <h1>Payment received</h1>
        <p>Your booking is confirmed. Return to the StorageKeys app to see it.</p>
    @elseif ($status === 'cancelled')
        <h1>Payment cancelled</h1>
        <p>No payment was taken. Return to the StorageKeys app to try again.</p>
    @elseif ($status === 'failed')
        <h1>Payment not completed</h1>
        <p>No payment was taken. Return to the StorageKeys app to try again.</p>
    @else
        <h1>Checking your payment</h1>
        <p>Return to the StorageKeys app. It will show the result of your payment.</p>
    @endif
    <a class="button" href="{{ $appUrl }}">Return to the app</a>
</main>
<script>window.location.replace(@json($appUrl));</script>
</body>
</html>
