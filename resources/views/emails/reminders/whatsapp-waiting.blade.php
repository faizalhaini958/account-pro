@extends('emails.layout')

{{-- G2-03: daily note to the owner when WhatsApp reminders are waiting. --}}
@section('content')
<h1>{{ $count }} peringatan WhatsApp untuk dihantar</h1>

<p>Salam {{ $user->name }},</p>

<p>
    <strong>{{ $tenant->name }}</strong> ada {{ $count }} peringatan bayaran yang perlu dihantar melalui WhatsApp.
    Setiap satu dibuka dalam WhatsApp dengan mesej siap ditulis; anda hanya perlu tekan Hantar.
    Peringatan yang tidak dihantar dalam {{ \App\Services\Messaging\ReminderPolicy::TASK_LIFETIME_DAYS }} hari akan dilangkau.
</p>

<p style="color: #64748b;">
    {{ $tenant->name }} has {{ $count }} payment {{ $count === 1 ? 'reminder' : 'reminders' }} to send on WhatsApp.
    Each opens in WhatsApp with the message ready; you only press Send.
    Reminders not sent within {{ \App\Services\Messaging\ReminderPolicy::TASK_LIFETIME_DAYS }} days are skipped.
</p>

<p style="text-align: center;">
    <a href="{{ $url }}" class="button">Hantar peringatan (Send reminders)</a>
</p>

<p style="color: #64748b; font-size: 13px;">
    Tidak mahu e-mel ini? Matikan di Tetapan → Peringatan. (Don't want this email? Turn it off in Settings → Reminders.)
</p>
@endsection
