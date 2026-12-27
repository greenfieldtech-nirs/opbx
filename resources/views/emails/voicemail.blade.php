<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <h1 style="font-size: 20px;">{{ $heading }}</h1>

    <p>
        From: {{ $caller }}<br>
        Received: {{ $received }}<br>
        Length: {{ $length }}
    </p>

    <p>{{ $audioLine }}</p>

    <p style="margin: 30px 0;">
        <a href="{{ $link }}" style="background-color: #2563eb; color: #ffffff; padding: 12px 24px; line-height: 20px; text-decoration: none; border-radius: 4px; display: inline-block;">Listen in OPBX</a>
    </p>

    <p>You need to sign in to OPBX to use this link.</p>

    @if ($attached)
        <p>The attached copy stays in your mailbox even after you delete the message in OPBX.</p>
    @endif
</body>
</html>
