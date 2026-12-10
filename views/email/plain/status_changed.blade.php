<x-mail::plain.notification>
{!! $translator->trans($blueprint->emailBodyKey(), [
    '{forum_url}' => $url->to('forum')->base(),
    '{type}' => $translator->trans('ianm-twofactor.email.status_type.'.$blueprint->type())
]) !!}
</x-mail::plain.notification>
