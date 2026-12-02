<!DOCTYPE html>
<html lang="en" class="h-full bg-paper">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 - Access Denied | B2B Haat</title>
    <x-brand.favicons />
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-full flex flex-col justify-between text-ink-800 antialiased font-sans">
    <!-- Mini Header -->
    <header class="bg-white border-b-2 border-ink-950 py-4 px-6">
        <div class="max-w-7xl mx-auto flex items-center justify-between">
            <a href="/" class="flex items-center gap-2.5 text-xl font-extrabold tracking-tight text-ink-900">
                <img src="{{ asset('images/brand/logo-mark.png') }}" alt="B2B Haat logo" width="40" height="40" class="w-10 h-10 object-contain shrink-0">
                <span>B2B Haat</span>
            </a>
            <a href="/" class="text-xs font-bold text-brand-700 hover:text-brand-800 transition">Back to Marketplace
            </a>
        </div>
    </header>

    <!-- Main 403 Hero -->
    <main class="flex-1 flex items-center justify-center px-4 py-16 sm:py-24">
        <div class="max-w-xl text-center space-y-6">
            <div class="relative inline-grid place-items-center w-40 h-40" aria-hidden="true">
                <span class="guilloche absolute inset-0 text-brand-200"></span>
                <span class="relative denomination text-6xl text-deal-700">403</span>
            </div>

            <div class="space-y-2">
                <h1 class="display text-[clamp(1.75rem,1.3rem+1.8vw,2.5rem)] text-ink-950">
                    Access Restricted
                </h1>
                <p class="text-sm text-ink-600 max-w-md mx-auto leading-relaxed">
                    {{ $exception->getMessage() ?: 'You do not have the required role or authorization to access this secured portal or invoice.' }}
                </p>
            </div>

            <!-- Helpful Quick Actions -->
            <div class="pt-4 flex flex-wrap items-center justify-center gap-3">
                <a href="/login" class="px-5 py-2.5 rounded-xl bg-brand-800 hover:bg-brand-700 text-white font-bold text-xs shadow-md transition">
                    Sign In with Another Account
                </a>
                <a href="/" class="px-5 py-2.5 rounded-xl bg-white border border-ink-300 hover:border-ink-400 text-ink-700 font-bold text-xs transition">
                    Return to Home
                </a>
                <a href="/seller/login" class="px-5 py-2.5 rounded-xl bg-ink-900 hover:bg-ink-800 text-white font-bold text-xs transition">
                    Seller Portal
                </a>
            </div>

            <!-- Customer Care Note -->
            <div class="pt-8 border-t border-ink-200 text-xs text-ink-500">
                @include('errors.partials.contact', ['fallback' => 'Ask the account owner or support to check your access.', 'intro' => 'Believe this is an error? Contact support.'])
            </div>
        </div>
    </main>

    <!-- Mini Footer -->
    <footer class="bg-white border-t border-ink-200 py-4 text-center text-xs text-ink-500">
        &copy; {{ date('Y') }} B2B Haat Marketplace. All rights reserved.
    </footer>
</body>
</html>
