<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-fundo antialiased dark:bg-zinc-900">
        <div class="flex min-h-svh flex-col items-center justify-center gap-6 p-6 md:p-10">
            <div class="flex w-full max-w-sm flex-col gap-4">
                <a href="{{ route('home') }}" class="flex flex-col items-center gap-2" wire:navigate>
                    <x-app-logo-icon class="size-16" />
                    <span class="text-lg font-semibold text-zinc-800 dark:text-white">Ravanet</span>
                </a>
                <div class="cartao flex flex-col gap-6 rounded-xl border border-zinc-200 p-6 shadow-xs dark:border-zinc-700 sm:p-8">
                    {{ $slot }}
                </div>
            </div>
        </div>
        @fluxScripts
    </body>
</html>
