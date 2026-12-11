<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        @php $isSfdiUser = auth()->user()?->student !== null; @endphp

        <title>{{ $title ?? \App\Support\PortalBranding::appName(sfdi: $isSfdiUser) }}</title>

        @include('partials.favicon', ['logo' => $isSfdiUser ? 'sfdi-logo.svg' : 'tdr-logo.svg'])
        @include('partials.analytics')

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link rel="stylesheet" href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600">

        @fluxAppearance

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky stashable collapsible class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="x-mark" />

            <flux:sidebar.header>
                <flux:sidebar.brand
                    href="{{ route('dashboard') }}"
                    :name="\App\Support\PortalBranding::appName(sfdi: $isSfdiUser)"
                    class="pointer-coarse:in-data-flux-sidebar-collapsed-desktop:absolute! pointer-coarse:in-data-flux-sidebar-collapsed-desktop:opacity-0!"
                >
                    <x-slot name="logo">
                        <img src="{{ asset('images/'.($isSfdiUser ? 'sfdi-logo.svg' : 'tdr-logo.svg')) }}" alt="" class="h-6 w-6 object-contain">
                    </x-slot>
                </flux:sidebar.brand>

                <flux:sidebar.collapse class="hidden lg:flex pointer-coarse:opacity-100!" />
            </flux:sidebar.header>

            <flux:sidebar.item id="tour-sidebar-dashboard" icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')">
                Dashboard
            </flux:sidebar.item>

            {{-- Fast Pass is a teacher/staff-side convenience over PageVisit::url(),
                 which only knows how to rebuild a {version}-parameterized route
                 (see PageVisit::url()) — StudentFolder.info pages aren't shaped
                 that way (e.g. sfdi.events.candidate is {candidate}-scoped), so
                 rather than generalize a shared, app-wide feature for one
                 portal, it's simply not offered to students. --}}
            @unless ($isSfdiUser)
                @php
                    $fastPassRecent = \App\Support\FastPass::recentFor(auth()->user());
                    $fastPassTop = \App\Support\FastPass::topFor(auth()->user());
                @endphp
                <div id="tour-sidebar-fastpass" class="px-2">
                    <flux:dropdown position="bottom" align="start">
                        <flux:button variant="ghost" icon="bolt" class="w-full justify-start in-data-flux-sidebar-collapsed-desktop:justify-center">
                            <span class="in-data-flux-sidebar-collapsed-desktop:hidden">Fast Pass</span>
                        </flux:button>

                        <flux:menu>
                            <flux:menu.group heading="Recently Visited">
                                @forelse ($fastPassRecent as $visit)
                                    @continue($visit->url === null)
                                    <flux:menu.item :href="$visit->url" wire:navigate>{{ $visit->displayLabel }}</flux:menu.item>
                                @empty
                                    <flux:menu.item disabled>No visits yet</flux:menu.item>
                                @endforelse
                            </flux:menu.group>

                            <flux:menu.group heading="Most Visited">
                                @forelse ($fastPassTop as $visit)
                                    @continue($visit->url === null)
                                    <flux:menu.item :href="$visit->url" wire:navigate>{{ $visit->displayLabel }}</flux:menu.item>
                                @empty
                                    <flux:menu.item disabled>No visits yet</flux:menu.item>
                                @endforelse
                            </flux:menu.group>
                        </flux:menu>
                    </flux:dropdown>
                </div>
            @endunless

            <flux:separator />

            @php
                $teacher = auth()->user()->teacher;
                $hasRegistrationAccess = $teacher?->hasActiveSchool()
                    && app(\App\Services\VersionInvitationEligibilityService::class)->hasAnyRegistrationAccess($teacher);
                $canAccessEvents = app(\App\Services\VersionRoleAssignmentService::class)->canAccessEventsSection(auth()->user());
            @endphp
            @if ($teacher?->onboarding_completed_at !== null)
                <flux:sidebar.item id="tour-sidebar-schools" icon="building-library" :href="route('schools.index')" :current="request()->routeIs('schools.*')">
                    Schools
                </flux:sidebar.item>

                @if ($teacher->hasActiveSchool())
                    <flux:sidebar.item id="tour-sidebar-students" icon="users" :href="route('students.index')" :current="request()->routeIs('students.*')">
                        Students
                    </flux:sidebar.item>
                @endif

                <flux:separator />

                <flux:sidebar.item id="tour-sidebar-organizations" icon="building-office-2" :href="route('organizations.index')" :current="request()->routeIs('organizations.*')">
                    Organizations
                </flux:sidebar.item>

                @if ($canAccessEvents)
                    <div id="tour-sidebar-events" class="ps-4">
                        <flux:sidebar.item icon="calendar" :href="route('events.index')" :current="request()->routeIs('events.*')">
                            Events
                        </flux:sidebar.item>
                    </div>
                @endif

                @if ($hasRegistrationAccess)
                    <div id="tour-sidebar-registrations" class="ps-8">
                        <flux:sidebar.item
                            icon="clipboard-document-list"
                            :href="route('registrations.index')"
                            :current="request()->routeIs('registrations.index', 'registrations.version', 'registrations.request-invitation', 'registrations.obligations', 'registrations.candidate', 'registrations.candidate.application-pdf')"
                        >
                            Registrations
                        </flux:sidebar.item>
                    </div>

                    <div id="tour-sidebar-results" class="ps-12">
                        <flux:sidebar.item
                            icon="chart-bar"
                            :href="route('registrations.results-index')"
                            :current="request()->routeIs('registrations.results-index', 'registrations.results')"
                        >
                            Results
                        </flux:sidebar.item>
                    </div>
                @endif
            @endif

            @php
                $student = auth()->user()->student;
            @endphp
            @if ($student)
                <flux:sidebar.item id="tour-sidebar-my-events" icon="calendar" :href="route('sfdi.events.index')" :current="request()->routeIs('sfdi.events.*')">
                    My Events
                </flux:sidebar.item>

                <flux:sidebar.item id="tour-sidebar-student-details" icon="identification" :href="route('sfdi.student-details')" :current="request()->routeIs('sfdi.student-details')">
                    Student Details
                </flux:sidebar.item>

                <flux:sidebar.item id="tour-sidebar-school" icon="building-library" :href="route('sfdi.school')" :current="request()->routeIs('sfdi.school')">
                    School
                </flux:sidebar.item>

                <flux:sidebar.item id="tour-sidebar-emergency-contacts" icon="phone" :href="route('sfdi.emergency-contacts')" :current="request()->routeIs('sfdi.emergency-contacts')">
                    Emergency Contacts
                </flux:sidebar.item>
            @endif

            @if (auth()->user()->isFounder())
                <flux:separator />

                <flux:sidebar.group heading="Founder" expandable :expanded="request()->cookie('sidebar_group_founder', '1') === '1'" data-sidebar-group-cookie="sidebar_group_founder">
                    <flux:sidebar.item icon="user-plus" :href="route('founder.add-teacher')" :current="request()->routeIs('founder.add-teacher')">
                        Add Teacher
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="user-circle" :href="route('founder.impersonate')" :current="request()->routeIs('founder.impersonate')">
                        Impersonate User
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="key" :href="route('founder.reset-teacher-password')" :current="request()->routeIs('founder.reset-teacher-password')">
                        Reset Teacher Password
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="calendar-days" :href="route('founder.event-deadlines')" :current="request()->routeIs('founder.event-deadlines')">
                        Event Deadlines
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="document-currency-dollar" :href="route('founder.invoices')" :current="request()->routeIs('founder.invoices')">
                        Invoices
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="arrow-path" :href="route('founder.merge-students')" :current="request()->routeIs('founder.merge-students')">
                        Merge Students
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="identification" :href="route('founder.student-folio')" :current="request()->routeIs('founder.student-folio')">
                        Student Folio
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="shield-check" :href="route('founder.teacher-verification')" :current="request()->routeIs('founder.teacher-verification')">
                        Teacher Verification
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="no-symbol" :href="route('founder.remove-bot-registrations')" :current="request()->routeIs('founder.remove-bot-registrations')">
                        Remove Bot-registrations
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="musical-note" :href="route('founder.voice-part-audit')" :current="request()->routeIs('founder.voice-part-audit')">
                        Voice Part Audit
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="bolt" :href="route('founder.trackable-pages')" :current="request()->routeIs('founder.trackable-pages')">
                        Trackable Pages
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="chat-bubble-left-right" :href="route('founder.issues')" :current="request()->routeIs('founder.issues')">
                        Issues
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="book-open" :href="route('founder.runbook')" :current="request()->routeIs('founder.runbook')">
                        Run Book
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif

            <flux:spacer />

            <flux:sidebar.item id="tour-sidebar-feedback" icon="chat-bubble-left-right" :href="route('feedback.index')" :current="request()->routeIs('feedback.index')">
                Feedback
            </flux:sidebar.item>

            <flux:sidebar.group heading="User Guides" icon="book-open" expandable :expanded="request()->cookie('sidebar_group_guides', '1') === '1'" data-sidebar-group-cookie="sidebar_group_guides">
                <flux:sidebar.item icon="document-text" :href="route('guides.show', 'student-guide')" target="_blank">
                    Student Guide
                </flux:sidebar.item>
                @unless ($isSfdiUser)
                    <flux:sidebar.item icon="document-text" :href="route('guides.show', 'teacher-guide')" target="_blank">
                        Teacher Guide
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="document-text" :href="route('guides.show', 'adjudicator-guide')" target="_blank">
                        Adjudicator Guide
                    </flux:sidebar.item>
                    @php $hasVersionRole = app(\App\Services\VersionRoleAssignmentService::class)->hasActiveOrSandboxVersionRole(auth()->user()); @endphp
                    {{-- The Founder supports every Event, so always has the Event Manager Guide. --}}
                    @if ($hasVersionRole || auth()->user()->isFounder())
                        <flux:sidebar.item icon="document-text" :href="route('guides.show', 'event-manager-guide')" target="_blank">
                            Event Manager Guide
                        </flux:sidebar.item>
                    @endif
                    @if ($hasVersionRole)
                        <flux:modal.trigger name="student-folder-slides">
                            <flux:sidebar.item icon="photo" x-on:click="Livewire.dispatch('student-folder-slides-opened')">
                                Student Folder Slides
                            </flux:sidebar.item>
                        </flux:modal.trigger>
                        <livewire:guides.student-folder-slides />
                    @endif
                @endunless
            </flux:sidebar.group>

            <flux:sidebar.item id="tour-sidebar-profile" icon="user" :href="route('settings.profile')" :current="request()->routeIs('settings.profile')">
                Profile
            </flux:sidebar.item>
            <flux:sidebar.item id="tour-sidebar-password" icon="key" :href="route('settings.password')" :current="request()->routeIs('settings.password')">
                Password
            </flux:sidebar.item>

            <div id="tour-sidebar-appearance" class="flex items-center gap-2 px-2 py-2 in-data-flux-sidebar-collapsed-desktop:justify-center" x-data="{ dark: document.documentElement.classList.contains('dark') }">
                <flux:icon.sun variant="micro" class="text-zinc-400" />
                <flux:switch x-model="dark" x-on:change="$flux.appearance = dark ? 'dark' : 'light'" class="in-data-flux-sidebar-collapsed-desktop:hidden" />
                <flux:icon.moon variant="micro" class="text-zinc-400 in-data-flux-sidebar-collapsed-desktop:hidden" />
            </div>

            <div class="flex items-center gap-2 px-2 py-2 in-data-flux-sidebar-collapsed-desktop:justify-center">
                @php $avatar = auth()->user()->avatarUrl(); @endphp
                @if($avatar)
                    <img src="{{ $avatar }}" alt="" class="h-7 w-7 rounded-full object-cover">
                @else
                    <flux:icon.user-circle class="h-7 w-7 text-zinc-400" />
                @endif
                <span class="text-sm text-zinc-600 dark:text-zinc-300 in-data-flux-sidebar-collapsed-desktop:hidden">{{ auth()->user()->sort_name }}</span>
            </div>

            <form id="tour-sidebar-logout" method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button type="submit" variant="ghost" icon="arrow-right-start-on-rectangle" class="w-full justify-start in-data-flux-sidebar-collapsed-desktop:justify-center">
                    <span class="in-data-flux-sidebar-collapsed-desktop:hidden">Log out</span>
                </flux:button>
            </form>
        </flux:sidebar>

        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />
            <flux:spacer />
        </flux:header>

        <flux:main>
            @if (session()->has('impersonator_id'))
                <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4">
                    <flux:callout.text>
                        You're impersonating {{ auth()->user()->first_name }} {{ auth()->user()->last_name }}.
                    </flux:callout.text>
                    <x-slot name="actions">
                        <form method="POST" action="{{ route('founder.stop-impersonating') }}">
                            @csrf
                            <flux:button type="submit" size="sm">
                                {{ session('impersonation_scope') === 'web_registration_manager' ? 'Return to Web Registration' : 'Return to Founder account' }}
                            </flux:button>
                        </form>
                    </x-slot>
                </flux:callout>
            @endif

            {{ $slot }}
        </flux:main>

        <flux:toast />

        @fluxScripts

        {{-- Persist expandable sidebar groups' open/closed state across page
             loads; the layout reads these cookies to render :expanded. --}}
        <script>
            document.addEventListener('lofi-disclosable-change', (e) => {
                const name = e.target.dataset?.sidebarGroupCookie;
                if (! name) return;
                document.cookie = `${name}=${e.target.value ? '1' : '0'}; path=/; max-age=31536000; SameSite=Lax`;
            });
        </script>
    </body>
</html>
