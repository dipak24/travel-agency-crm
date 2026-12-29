{{-- The email is isolated in a sandboxed frame: its styles can't leak into the panel and nothing in it can run. --}}
<div>
    <p style="margin:0 0 12px;font-size:14px;">
        <span style="font-weight:600;">Subject:</span>
        {{ $subject !== '' ? $subject : '(no subject)' }}
    </p>

    <iframe
        title="Email preview"
        sandbox
        srcdoc="{{ $email }}"
        style="width:100%;height:65vh;border:1px solid #e5e7eb;border-radius:8px;background:#f4f5f7;"
    ></iframe>
</div>
