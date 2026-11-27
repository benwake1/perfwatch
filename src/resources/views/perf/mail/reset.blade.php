<!doctype html>
<html><body style="margin:0;padding:24px;background:#f6f6f3;font-family:-apple-system,system-ui,Segoe UI,Roboto,sans-serif;color:#1d1d1b;font-size:14px;line-height:1.5">
<div style="max-width:520px;margin:0 auto">
  <p style="margin:0 0 4px;font-weight:700;font-size:16px">{{ \App\Support\Brand::name() }}</p>
  <div style="background:#fff;border:1px solid #e4e4df;border-radius:10px;padding:18px 20px">
    <p style="margin:0 0 12px">Hi {{ $user->name }},</p>
    <p style="margin:0 0 16px">Someone asked to reset the password for your {{ \App\Support\Brand::name() }} account. Use the button to choose a new one. The link works once and expires in {{ $minutes }} minutes.</p>
    <p style="margin:0 0 16px"><a href="{{ $url }}" style="display:inline-block;padding:9px 16px;border-radius:8px;background:#1d1d1b;color:#fff;text-decoration:none;font-weight:600">Choose a new password</a></p>
    <p style="margin:0;color:#6f6f69">If that wasn't you, ignore this email: your password stays as it is.</p>
  </div>
</div>
</body></html>
