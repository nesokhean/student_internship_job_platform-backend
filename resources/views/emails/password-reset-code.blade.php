<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Password reset code</title>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;font-family:Arial,Helvetica,sans-serif;color:#111827;">
    <div style="max-width:480px;margin:0 auto;padding:32px 16px;">
        <div style="background:#ffffff;border-radius:12px;padding:32px;text-align:center;">
            <h1 style="margin:0 0 8px;font-size:20px;line-height:1.3;">Your password reset code</h1>
            <p style="margin:0 0 24px;font-size:14px;line-height:1.5;color:#6b7280;">
                Enter this code to set a new password. It expires in {{ $expiresInMinutes }} minutes.
            </p>

            <div style="font-size:36px;font-weight:bold;letter-spacing:8px;padding:16px;background:#f3f4f6;border-radius:8px;color:#111827;">
                {{ $code }}
            </div>

            <p style="margin:24px 0 0;font-size:13px;line-height:1.5;color:#6b7280;">
                If you did not request a password reset, you can safely ignore this email.
            </p>
        </div>
    </div>
</body>
</html>
