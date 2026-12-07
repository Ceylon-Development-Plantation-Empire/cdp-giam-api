CDP Global Identity & Access Management (GIAM)
==============================================

Hello {{ $user->name }},

@if($isReset)
Your GIAM temporary password has been reset by an administrator. Use the details below to sign in:
@else
Your GIAM account has been created by an administrator. Use the details below to sign in:
@endif

ACCOUNT INFORMATION
-------------------
Username: {{ $user->username }}
Temporary Password: {{ $temporaryPassword }}
Sign-in URL: {{ $loginUrl }}
Expires At: {{ $expiresAtFormatted }}

MANDATORY SECURITY NOTICE
-------------------------
- This temporary password expires on {{ $expiresAtFormatted }} or as soon as you set your new password, whichever comes first.
- On your first sign-in, you must set a new password.
- After that, you can use the same username and password for GIAM and the applications you have access to.
- You can change your password up to 2 times every 30 days. After that, contact HR for a new temporary password.
- Never share your password. Administrators will never ask for it.

If you did not anticipate receiving this email or need help, please contact HR immediately.

--
This is an automated administrative delivery from the CDP Global Identity & Access Management service.
Please do not reply directly to this email.
