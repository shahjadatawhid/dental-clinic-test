@php
    // A specific reason given by the app (e.g. "Printing prescriptions is turned off")
    // is shown; the framework's generic wording is replaced by the access explanation.
    $reason = isset($exception) ? trim((string) $exception->getMessage()) : '';
    $generic = ['', 'Forbidden', 'This action is unauthorized.', 'User does not have the right permissions.', 'User does not have the right roles.'];
@endphp
@include('errors.layout', [
    'code' => 403,
    'icon' => 'lock-closed',
    'heading' => in_array($reason, $generic, true) ? __('You don’t have access to this page') : __('This can’t be done'),
    'message' => in_array($reason, $generic, true)
        ? __('Your role doesn’t include this part of the system. If you need it for your work, ask the clinic administrator to update your access.')
        : $reason,
])
