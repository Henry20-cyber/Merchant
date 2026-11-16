<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Welcome to Account</title>
</head>
<body style="margin:0;background:#f1f5f9;font-family:Arial,sans-serif;color:#0f172a">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:24px 12px">
    <tr><td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;background:#fff;border-radius:16px;padding:32px">
            <tr><td>
                <p style="margin:0 0 20px;font-size:22px;font-weight:700;color:#312e81">Account</p>
                <h1 style="font-size:24px;margin:0 0 12px">Welcome, {{ $user->name }}!</h1>
                <p style="font-size:15px;line-height:1.6;color:#475569">Your Account registration for <strong>{{ $business->name }}</strong> is complete.</p>
                <h2 style="font-size:17px;margin-top:28px">Your account information</h2>
                <p style="line-height:1.7;color:#475569">Merchant ID: <strong>{{ $business->merchant_id }}</strong><br>This ID identifies your business when contacting Account support or managing your workspace.<br>Verified email: {{ $user->email }}</p>
                <p style="margin:24px 0"><a href="{{ $loginUrl }}" style="display:inline-block;background:#4f46e5;color:white;text-decoration:none;padding:13px 20px;border-radius:10px;font-weight:700">Log in to Account</a></p>
                <h2 style="font-size:17px;margin-top:28px">Getting started</h2>
                <ol style="padding-left:22px;line-height:1.8;color:#475569">
                    <li>Complete your business profile.</li><li>Configure your business branches.</li><li>Add your products and services.</li><li>Configure inventory and stock.</li><li>Invite employees and assign appropriate roles.</li><li>Explore sales, receipts and financial analytics.</li>
                </ol>
                <h2 style="font-size:17px;margin-top:28px">Keep your account secure</h2>
                <ul style="padding-left:22px;line-height:1.8;color:#475569">
                    <li>Never share your account credentials.</li><li>Use a strong, unique password.</li><li>Restrict access to authorized employees.</li><li>Contact Account support if you notice suspicious activity.</li>
                </ul>
                <p style="margin-top:28px;font-size:13px;line-height:1.7;color:#64748b">
                    Need help? Visit the <a href="{{ $helpUrl }}" style="color:#4338ca">Account Help Centre</a>
                    @if ($supportWhatsapp)
                        or message <a href="https://wa.me/{{ $supportWhatsapp }}" style="color:#4338ca">Account Support on WhatsApp</a>
                    @endif
                    @if ($supportEmail)
                        or email <a href="mailto:{{ $supportEmail }}" style="color:#4338ca">{{ $supportEmail }}</a>
                    @endif
                    .
                </p>
            </td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
