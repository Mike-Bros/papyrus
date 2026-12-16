@props([
    'label',
])

{{--
    The ruled "or" line between sign-in methods. One component, so the passkey block and the SSO
    block on the login page draw the same line.
--}}
<div {{ $attributes->merge(['class' => 'relative']) }}>
    <div class="absolute inset-0 flex items-center">
        <div class="w-full border-t border-zinc-200 dark:border-zinc-700"></div>
    </div>
    <div class="relative flex justify-center text-xs uppercase">
        <span class="px-2 text-zinc-600 dark:text-zinc-400 bg-white dark:bg-zinc-900">
            {{ $label }}
        </span>
    </div>
</div>
