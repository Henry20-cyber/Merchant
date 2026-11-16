Welcome to Account, {{ $user->name }}!

Your Account registration for {{ $business->name }} is complete.

Merchant ID: {{ $business->merchant_id }}
This ID identifies your business when contacting support or managing your workspace.
Verified email: {{ $user->email }}
Log in: {{ $loginUrl }}

Getting started:
1. Complete your business profile.
2. Configure your business branches.
3. Add products and services.
4. Configure inventory and stock.
5. Invite employees and assign appropriate roles.
6. Explore sales, receipts and financial analytics.

Security: Never share your account credentials. Use a strong, unique password. Restrict access to authorized employees. Contact Account support if you notice suspicious activity.

Help Centre: {{ $helpUrl }}
@if($supportWhatsapp)WhatsApp support: https://wa.me/{{ $supportWhatsapp }}@endif
@if($supportEmail)Support: {{ $supportEmail }}@endif
