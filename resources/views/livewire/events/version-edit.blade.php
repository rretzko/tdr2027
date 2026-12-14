<div>
    <x-live-payments-sandbox-warning :version="$version" />

    {{-- Breadcrumb --}}
    <div class="flex items-center gap-2 mb-1 text-sm text-zinc-500">
        <a href="{{ route('events.index') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Events</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <a href="{{ route('events.show', $version->event) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">{{ $version->event->name }}</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <span>{{ $version->name }}</span>
    </div>

    <flux:heading size="xl" class="mb-1">{{ $version->name }}</flux:heading>
    <flux:text size="sm" class="text-zinc-500 mb-6">Version configuration</flux:text>

    <x-readiness-card :version="$version" :summary="$readinessSummary" class="mb-6" />

    <flux:tab.group>
        <flux:tabs wire:model="activeTab">
            <flux:tab name="general">General</flux:tab>
            <flux:tab name="dates">Dates</flux:tab>
            <flux:tab name="fees">Fees</flux:tab>
            <flux:tab name="requirements">Requirements</flux:tab>
            <flux:tab name="application">Application</flux:tab>
            <flux:tab name="obligations">Obligations</flux:tab>
            <flux:tab name="payments">Payments</flux:tab>
            <flux:tab name="roles">Roles</flux:tab>
        </flux:tabs>

        {{-- General --}}
        <flux:tab.panel name="general">
            <div class="mt-6 space-y-6 max-w-2xl">
                <div class="grid grid-cols-1 gap-4">
                    <flux:field>
                        <flux:label>Version Name</flux:label>
                        <flux:input wire:model="name" />
                        <flux:error name="name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Short Name</flux:label>
                        <flux:input wire:model="short_name" />
                        <flux:error name="short_name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Senior Class Of</flux:label>
                        <flux:input wire:model="senior_class_of" type="number" min="2000" max="2100" />
                        <flux:error name="senior_class_of" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Eligible Grades</flux:label>
                        <flux:description>Grades eligible to register for this Version, translated to graduating class years using Senior Class Of above. Leave empty to allow any grade (subject to the Event's own eligible grades).</flux:description>
                        <div class="flex flex-wrap gap-3">
                            @foreach ($gradeOptions as $grade)
                                <label class="flex items-center gap-1.5 text-sm cursor-pointer">
                                    <flux:checkbox wire:model="eligible_grades" value="{{ $grade }}" />
                                    Grade {{ $grade }}
                                </label>
                            @endforeach
                        </div>
                        <flux:error name="eligible_grades" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Status</flux:label>
                        <flux:select wire:model="status">
                            @foreach ($statuses as $s)
                                <flux:select.option value="{{ $s->value }}">{{ $s->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="status" />
                        @if ($activation_blockers !== [])
                            <ul class="mt-2 space-y-1 text-sm">
                                @foreach ($activation_blockers as $blocker)
                                    <li>
                                        <a href="{{ $blocker['url'] }}" wire:navigate class="text-red-600 dark:text-red-400 underline underline-offset-2 hover:text-red-800 dark:hover:text-red-300">{{ $blocker['question'] }}</a>
                                    </li>
                                @endforeach
                            </ul>
                            <flux:link href="{{ route('events.versions.readiness', $version) }}" wire:navigate class="text-sm mt-2 inline-block">Open the setup checklist</flux:link>
                        @endif
                    </flux:field>

                    <flux:field>
                        <flux:label>Application Type</flux:label>
                        <flux:select wire:model="application_type">
                            @foreach ($applicationTypes as $at)
                                <flux:select.option value="{{ $at->value }}">{{ $at->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>Type of application that the student will use.</flux:description>
                        <flux:error name="application_type" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Audition Type</flux:label>
                        <flux:select wire:model.live="audition_type">
                            @foreach ($auditionTypes as $at)
                                <flux:select.option value="{{ $at->value }}">{{ $at->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="audition_type" />
                    </flux:field>

                    @if ($audition_type === 'in_person')
                        <flux:field>
                            <flux:label>Audition Slot (minutes)</flux:label>
                            <flux:input wire:model="audition_timeslot" type="number" min="5" max="120" />
                            <flux:description>Duration per candidate for in-person scheduling.</flux:description>
                            <flux:error name="audition_timeslot" />
                        </flux:field>
                    @endif

                    <flux:field>
                        <flux:label>Upload Type</flux:label>
                        <flux:select wire:model.live="upload_type">
                            @foreach ($uploadTypes as $ut)
                                <flux:select.option value="{{ $ut->value }}">{{ $ut->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="upload_type" />
                    </flux:field>

                    @if (in_array($upload_type, ['audio', 'video'], true))
                        <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-4">
                            <div>
                                <flux:heading size="sm">Expected Upload Files</flux:heading>
                                <flux:description>Generic file labels a Candidate is expected to upload (e.g. scales, solo, quintet). Order controls display order.</flux:description>
                            </div>

                            @if (count($upload_files) > 0)
                                <div class="space-y-2">
                                    @foreach ($upload_files as $id => $file)
                                        <div class="flex items-center gap-3" wire:key="upload-file-{{ $id }}">
                                            <span
                                                class="inline-flex items-center justify-center w-6 h-6 rounded-full text-xs font-semibold text-white shrink-0"
                                                style="background-color: {{ $this->uploadFileOrderColor((int) $file['order_by']) }}"
                                            >{{ $file['order_by'] }}</span>
                                            <div class="w-16 shrink-0">
                                                <flux:input wire:model="upload_files.{{ $id }}.order_by" type="number" min="1" max="99" />
                                            </div>
                                            <div class="flex-1">
                                                <flux:input wire:model="upload_files.{{ $id }}.name" />
                                            </div>
                                            <flux:button
                                                size="sm" variant="ghost" icon="x-mark"
                                                wire:click="removeUploadFile({{ $id }})"
                                                wire:confirm="Remove &quot;{{ $file['name'] }}&quot; from expected uploads?"
                                            >
                                                Remove
                                            </flux:button>
                                        </div>
                                    @endforeach
                                </div>

                                <flux:error name="upload_files" />
                                <flux:button size="sm" wire:click="saveUploadFiles">Save Upload Files</flux:button>
                            @else
                                <flux:text size="sm" class="text-zinc-400">No upload files defined yet.</flux:text>
                            @endif

                            <div class="flex items-end gap-3 pt-2 border-t border-zinc-200 dark:border-zinc-700">
                                <flux:field class="flex-1">
                                    <flux:label>New File Label</flux:label>
                                    <flux:input wire:model="new_upload_file_name" placeholder="e.g. scales" autocomplete="off" />
                                    <flux:error name="new_upload_file_name" />
                                </flux:field>
                                <flux:button wire:click="addUploadFile">Add</flux:button>
                            </div>
                        </div>
                    @endif

                    <flux:field>
                        <flux:label>Judge Count</flux:label>
                        <flux:input wire:model="judge_count" type="number" min="1" max="20" />
                        <flux:description>Number of actual judges in each audition room.</flux:description>
                        <flux:error name="judge_count" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Score Order</flux:label>
                        <flux:select wire:model="score_order">
                            @foreach ($scoreOrders as $so)
                                <flux:select.option value="{{ $so->value }}">{{ $so->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="score_order" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Cut-off Strategy</flux:label>
                        <flux:select wire:model="cutoff_strategy">
                            <flux:select.option value="">— none —</flux:select.option>
                            @foreach ($cutoffStrategies as $cs)
                                <flux:select.option value="{{ $cs->value }}">{{ $cs->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>How Ensemble Cut-offs assigns candidates to Ensembles. Required before the Tab Room's Ensemble Cut-offs sub-module can be used.</flux:description>
                        <flux:error name="cutoff_strategy" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Pitch File Visibility</flux:label>
                        <flux:select wire:model="pitch_file_visibility">
                            @foreach ($pitchVisibilities as $pv)
                                <flux:select.option value="{{ $pv->value }}">{{ $pv->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="pitch_file_visibility" />
                    </flux:field>

                    <flux:field>
                        <flux:checkbox wire:model="share_results" label="Share Results" />
                        <flux:description>Combined audition results will be automatically shared with the participating teachers when the results are released. The student's name and school are NOT included in this report.</flux:description>
                        <flux:error name="share_results" />
                    </flux:field>

                    <flux:field>
                        <flux:checkbox wire:model="judge_survey" label="Judge check-ins" />
                        <flux:description>At one-third, two-thirds and one-to-go, judges get a short congratulations and up to three optional questions about focus, obstacles and their listening setup. Answers appear on the Scorecard's Adjudication tab, combined and never by judge.</flux:description>
                        <flux:error name="judge_survey" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Max Registrants</flux:label>
                        <flux:input wire:model="max_registrants" type="number" min="0" placeholder="No limit" />
                        <flux:error name="max_registrants" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Max Upper Voice Registrants</flux:label>
                        <flux:input wire:model="max_upper_voice_registrants" type="number" min="0" placeholder="No limit" />
                        <flux:error name="max_upper_voice_registrants" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Audition Cap Per School</flux:label>
                        <flux:input wire:model="audition_cap_per_school" type="number" min="0" placeholder="No limit" />
                        <flux:description>Max active candidates one school may have per audition group (Ensembles sharing a Voice Part count as one group). Leave blank for no limit.</flux:description>
                        <flux:error name="audition_cap_per_school" />
                    </flux:field>
                </div>

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:button variant="primary" wire:click="saveGeneral">
                    Save General Settings
                </flux:button>
            </div>
        </flux:tab.panel>

        {{-- Dates --}}
        <flux:tab.panel name="dates">
            <div class="mt-6 space-y-6 max-w-2xl">
                @foreach ($dateTypes as $dateType)
                    @php $key = $dateType->value; @endphp
                    <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4">
                        <flux:heading size="sm" class="mb-3">{{ $dateType->label() }}</flux:heading>
                        <div class="grid grid-cols-1 gap-4">
                            <flux:field>
                                <flux:label>Start</flux:label>
                                <flux:input wire:model="date_start.{{ $key }}" type="datetime-local" />
                                <flux:error name="date_start.{{ $key }}" />
                            </flux:field>

                            @if ($dateType->hasEndAt())
                                <flux:field>
                                    <flux:label>End</flux:label>
                                    <flux:input wire:model="date_end.{{ $key }}" type="datetime-local" />
                                    <flux:error name="date_end.{{ $key }}" />
                                </flux:field>
                            @endif
                        </div>
                    </div>
                @endforeach

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:button variant="primary" wire:click="saveDates">
                    Save Dates
                </flux:button>
            </div>
        </flux:tab.panel>

        {{-- Fees --}}
        <flux:tab.panel name="fees">
            <div class="mt-6 space-y-4 max-w-md">
                <flux:callout variant="info" icon="information-circle">
                    <flux:callout.text>Enter amounts in dollars (e.g. 20.00). Zero means no charge.</flux:callout.text>
                </flux:callout>

                <flux:field>
                    <flux:label>Registration Fee</flux:label>
                    <flux:input wire:model="fee_registration" type="number" min="0" step="0.01" prefix="$" />
                    <flux:error name="fee_registration" />
                </flux:field>

                <flux:field>
                    <flux:label>On-Site Registration Fee</flux:label>
                    <flux:input wire:model="fee_on_site_registration" type="number" min="0" step="0.01" prefix="$" />
                    <flux:error name="fee_on_site_registration" />
                </flux:field>

                <flux:field>
                    <flux:label>Participation Fee</flux:label>
                    <flux:input wire:model="fee_participation" type="number" min="0" step="0.01" prefix="$" />
                    <flux:error name="fee_participation" />
                </flux:field>

                <flux:field>
                    <flux:label>E-Payment Surcharge</flux:label>
                    <flux:input wire:model="fee_epayment_surcharge" type="number" min="0" step="0.01" prefix="$" />
                    <flux:error name="fee_epayment_surcharge" />
                </flux:field>

                <flux:field>
                    <flux:label>Housing Fee</flux:label>
                    <flux:input wire:model="fee_housing" type="number" min="0" step="0.01" prefix="$" />
                    <flux:error name="fee_housing" />
                </flux:field>

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:button variant="primary" wire:click="saveFees">
                    Save Fees
                </flux:button>
            </div>
        </flux:tab.panel>

        {{-- Requirements --}}
        <flux:tab.panel name="requirements">
            <div class="mt-6 space-y-6 max-w-2xl">
                <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-4">
                    <flux:heading size="sm">Membership</flux:heading>

                    <flux:checkbox wire:model="membership_card" label="Membership card required" />

                    <flux:field>
                        <flux:label>Membership Valid Thru</flux:label>
                        <flux:input wire:model="membership_valid_thru" type="date" />
                        <flux:description>Leave blank if any valid membership is accepted.</flux:description>
                        <flux:error name="membership_valid_thru" />
                    </flux:field>
                </div>

                <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-2">
                    <flux:heading size="sm">Mail</flux:heading>
                    <flux:checkbox wire:model="mail_required" label="Teachers must mail physical materials to complete registration" />
                    <flux:text size="sm" class="text-zinc-500">
                        Signed applications, checks, membership cards, forms — even if the application itself is online.
                        When checked, the setup checklist asks for a postmark deadline and a mail-to address.
                    </flux:text>
                </div>

                <div>
                    <flux:heading size="base" class="mb-3">Optional Fields Collected at Registration</flux:heading>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <flux:card size="sm">
                            <flux:heading size="sm" class="mb-3">Candidate</flux:heading>
                            <div class="space-y-3">
                                <flux:checkbox wire:model="birthday" label="Birthday" />
                                <flux:checkbox wire:model="shirt_size" label="Shirt Size" />
                                <flux:checkbox wire:model="height" label="Height" />
                                <flux:checkbox wire:model="home_address" label="Home Address" />
                            </div>
                        </flux:card>

                        <flux:card size="sm">
                            <flux:heading size="sm" class="mb-3">Emergency Contact</flux:heading>
                            <div class="space-y-3">
                                <flux:checkbox wire:model="emergency_contact_name" label="Emergency Contact Name" />
                                <flux:checkbox wire:model="emergency_contact_cell" label="Emergency Contact Cell" />
                                <flux:checkbox wire:model="emergency_contact_email" label="Emergency Contact Email" />
                            </div>
                        </flux:card>

                        <flux:card size="sm">
                            <flux:heading size="sm" class="mb-3">Other</flux:heading>
                            <div class="space-y-3">
                                <flux:checkbox wire:model="teacher_cell" label="Teacher Cell" />
                            </div>
                        </flux:card>
                    </div>
                </div>

                <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-4">
                    <flux:heading size="sm">Eligible Counties</flux:heading>
                    <flux:description>Leave all unchecked to allow any county.</flux:description>

                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 max-h-64 overflow-y-auto pr-1">
                        @foreach ($counties as $county)
                            <flux:checkbox
                                wire:model="selected_county_ids"
                                value="{{ $county->id }}"
                                label="{{ $county->name }}"
                            />
                        @endforeach
                    </div>
                    <flux:error name="selected_county_ids" />
                </div>

                @if ($eventEnsembles->isNotEmpty())
                    <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-4">
                        <div>
                            <flux:heading size="sm">Ensemble Fill Order</flux:heading>
                            <flux:description>Set the priority order for ensemble assignment when multiple ensembles share a candidate pool. Lower numbers fill first.</flux:description>
                        </div>

                        <div class="space-y-2">
                            @foreach ($eventEnsembles as $ensemble)
                                <div class="flex items-center gap-3" wire:key="ensemble-order-{{ $ensemble->id }}">
                                    <span class="text-sm text-zinc-700 dark:text-zinc-300">{{ $ensemble->name }}</span>
                                    <div class="w-20 shrink-0">
                                        <flux:input
                                            wire:model="ensemble_order.{{ $ensemble->id }}"
                                            type="number" min="1" max="99"
                                        />
                                    </div>
                                    @if ($ensemble->abbreviation)
                                        <flux:badge color="zinc" size="sm">{{ $ensemble->abbreviation }}</flux:badge>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        <flux:button size="sm" wire:click="saveEnsembleOrder">
                            Save Ensemble Order
                        </flux:button>
                    </div>
                @endif

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:button variant="primary" wire:click="saveRequirements">
                    Save Requirements
                </flux:button>
            </div>
        </flux:tab.panel>

        {{-- Application --}}
        <flux:tab.panel name="application">
            <div class="mt-6 space-y-4 max-w-3xl">
                <div class="flex flex-wrap items-center gap-2">
                    @if ($application_status === 'published')
                        <flux:badge color="green">Published</flux:badge>
                        @if ($application_published_at)
                            <flux:text size="sm" class="text-zinc-500">since {{ $application_published_at }}</flux:text>
                        @endif
                    @else
                        <flux:badge color="zinc">Draft</flux:badge>
                    @endif
                </div>

                @php $applicationTokens = \App\Support\CandidateApplicationData::tokenDescriptions(); @endphp

                <flux:callout variant="info" icon="information-circle">
                    <flux:callout.text>
                        The header, candidate summary, and fee amounts are rendered automatically from this Version's
                        real data — only the schedule, policies, and endorsement text below are authored here.
                        Schedule and Policies are optional and only appear on the document when filled in.
                        Available merge fields:
                        @foreach ($applicationTokens as $token => $description)
                            <code class="font-mono text-xs">{{ '{' . '{' . $token . '}' . '}' }}</code>@if (! $loop->last), @endif
                        @endforeach
                        — replaced with real values when generated for a candidate, or use the "Insert token" button
                        below each field to avoid typos.
                    </flux:callout.text>
                </flux:callout>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>Schedule (optional)</flux:label>
                        <x-merge-token-picker :tokens="$applicationTokens" target="scheduleEditor" />
                    </div>
                    <flux:editor wire:model="schedule_body" x-ref="scheduleEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                    <flux:error name="schedule_body" />
                </flux:field>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>Policies (optional)</flux:label>
                        <x-merge-token-picker :tokens="$applicationTokens" target="policiesEditor" />
                    </div>
                    <flux:editor wire:model="policies_body" x-ref="policiesEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                    <flux:error name="policies_body" />
                </flux:field>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>Student Endorsement</flux:label>
                        <x-merge-token-picker :tokens="$applicationTokens" target="studentEditor" />
                    </div>
                    <flux:editor wire:model="student_endorsement_body" x-ref="studentEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                    <flux:error name="student_endorsement_body" />
                </flux:field>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>Parent/Guardian Endorsement</flux:label>
                        <x-merge-token-picker :tokens="$applicationTokens" target="parentEditor" />
                    </div>
                    <flux:editor wire:model="parent_endorsement_body" x-ref="parentEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                    <flux:error name="parent_endorsement_body" />
                </flux:field>

                @if ($version->application_type === \App\Enums\ApplicationType::Pdf)
                    <flux:field>
                        <div class="flex items-center justify-between gap-2">
                            <flux:label>Teacher/Principal Endorsement</flux:label>
                            <x-merge-token-picker :tokens="$applicationTokens" target="teacherEditor" />
                        </div>
                        <flux:editor wire:model="teacher_principal_endorsement_body" x-ref="teacherEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                        <flux:error name="teacher_principal_endorsement_body" />
                    </flux:field>
                @endif

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <div class="flex flex-wrap gap-3">
                    <flux:button variant="filled" wire:click="saveApplication">
                        Save
                    </flux:button>

                    @if ($application_status === 'published')
                        <flux:button
                            variant="filled"
                            wire:click="unpublishApplication"
                            wire:confirm="Unpublish the Candidate Application? It will be hidden from candidate records until you republish."
                        >
                            Unpublish
                        </flux:button>
                    @else
                        <flux:button variant="primary" wire:click="publishApplication">
                            Publish
                        </flux:button>
                    @endif

                    <flux:modal.trigger name="application-preview">
                        <flux:button variant="ghost" icon="eye" wire:click="$refresh">
                            Preview
                        </flux:button>
                    </flux:modal.trigger>

                    <flux:button variant="ghost" icon="arrow-down-tray" wire:click="downloadApplicationPreviewPdf">
                        Print Preview PDF
                    </flux:button>
                </div>
            </div>
        </flux:tab.panel>

        <flux:modal name="application-preview" class="md:w-[48rem]">
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">Candidate Application</flux:heading>
                    <flux:subheading>Preview — {{ $version->name }}</flux:subheading>
                </div>

                <flux:callout variant="secondary" icon="information-circle">
                    <flux:callout.text>
                        This reflects your current unsaved edits with merge fields resolved against sample candidate
                        data, exactly as the document is structured. It does not save or publish anything.
                    </flux:callout.text>
                </flux:callout>

                @if (trim(strip_tags($student_endorsement_body)) === '' && trim(strip_tags($parent_endorsement_body)) === '')
                    <flux:text class="text-zinc-500">Nothing to preview yet — add some endorsement text first.</flux:text>
                @else
                    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 max-h-[32rem] overflow-y-auto">
                        @include('candidate-application.document', [
                            'version' => $version,
                            'data' => $applicationPreviewData,
                            'studentBody' => $applicationPreviewStudentBody,
                            'parentBody' => $applicationPreviewParentBody,
                            'teacherBody' => $applicationPreviewTeacherBody,
                            'scheduleBody' => $applicationPreviewScheduleBody,
                            'policiesBody' => $applicationPreviewPoliciesBody,
                            'showTeacherSection' => $version->application_type === \App\Enums\ApplicationType::Pdf,
                        ])
                    </div>
                @endif

                <div class="flex gap-2">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">Close</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>

        {{-- Obligations --}}
        <flux:tab.panel name="obligations">
            <div class="mt-6 space-y-4 max-w-3xl">
                <div class="flex flex-wrap items-center gap-2">
                    @if ($obligation_status === 'published')
                        <flux:badge color="green">Published</flux:badge>
                        @if ($obligation_published_at)
                            <flux:text size="sm" class="text-zinc-500">since {{ $obligation_published_at }}</flux:text>
                        @endif
                    @else
                        <flux:badge color="zinc">Draft</flux:badge>
                    @endif

                    @if ($obligation_response_count > 0)
                        <flux:badge color="amber" size="sm">{{ $obligation_response_count }} teacher response{{ $obligation_response_count === 1 ? '' : 's' }}</flux:badge>
                    @endif
                </div>

                @php $obligationTokens = \App\Models\VersionObligation::tokenDescriptions(); @endphp

                <flux:callout variant="info" icon="information-circle">
                    <flux:callout.text>
                        Available merge fields:
                        @foreach ($obligationTokens as $token => $description)
                            <code class="font-mono text-xs">{{ '{' . '{' . $token . '}' . '}' }}</code>@if (! $loop->last), @endif
                        @endforeach
                        — replaced with this Version's values when a teacher views or accepts.
                    </flux:callout.text>
                </flux:callout>

                <flux:field>
                    <flux:label>Title (optional)</flux:label>
                    <flux:input wire:model="obligation_title" placeholder="Teacher Obligations" />
                    <flux:error name="obligation_title" />
                </flux:field>

                <flux:field>
                    <div class="flex items-center justify-between gap-2">
                        <flux:label>Obligations Text</flux:label>
                        <x-merge-token-picker :tokens="$obligationTokens" target="obligationEditor" />
                    </div>
                    <flux:editor wire:model="obligation_body" x-ref="obligationEditor" toolbar="heading bold italic underline | bullet ordered blockquote | link" />
                    <flux:error name="obligation_body" />
                </flux:field>

                @if ($errors->any())
                    <flux:callout variant="danger" icon="exclamation-triangle">
                        <flux:callout.text>Please correct the errors above.</flux:callout.text>
                    </flux:callout>
                @endif

                <div class="flex flex-wrap gap-3">
                    <flux:button variant="filled" wire:click="saveObligation">
                        Save
                    </flux:button>

                    @if ($obligation_status === 'published')
                        <flux:button
                            variant="filled"
                            wire:click="unpublishObligation"
                            wire:confirm="Unpublish these obligations? Teachers will no longer be able to view or respond until you republish."
                        >
                            Unpublish
                        </flux:button>
                    @else
                        <flux:button variant="primary" wire:click="publishObligation">
                            Publish
                        </flux:button>
                    @endif

                    <flux:modal.trigger name="obligation-preview">
                        <flux:button variant="ghost" icon="eye" wire:click="$refresh">
                            Preview
                        </flux:button>
                    </flux:modal.trigger>
                </div>
            </div>
        </flux:tab.panel>

        <flux:modal name="obligation-preview" class="md:w-[42rem]">
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ $obligation_title !== '' ? $obligation_title : 'Teacher Obligations' }}</flux:heading>
                    <flux:subheading>Preview — {{ $version->name }}</flux:subheading>
                </div>

                <flux:callout variant="secondary" icon="information-circle">
                    <flux:callout.text>
                        This reflects your current unsaved edits with merge fields resolved, exactly as an invited teacher will see it. It does not save or publish anything.
                    </flux:callout.text>
                </flux:callout>

                @if (trim(strip_tags($obligationPreviewBody)) === '')
                    <flux:text class="text-zinc-500">Nothing to preview yet — add some obligations text first.</flux:text>
                @else
                    {{-- Explicit white/black, not dark:-adaptive classes — this
                         previews an actual document a teacher will read and
                         sign off on, so like the Candidate Application view
                         (candidate-application/document.blade.php) it should
                         always look like paper, regardless of the app's theme. --}}
                    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4" style="background-color: #ffffff;">
                        <div class="obligation-content" style="color: #000000;">
                            {!! $obligationPreviewBody !!}
                        </div>
                    </div>
                @endif

                <div class="flex gap-2">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">Close</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>

        {{-- Payments --}}
        <flux:tab.panel name="payments">
            <div class="mt-6 space-y-8 max-w-2xl">
                <div>
                    <flux:heading size="sm" class="mb-1">Vendor Credential</flux:heading>
                    <flux:text size="sm" class="text-zinc-500 mb-4">
                        Belongs to {{ $version->event->name }}, not just this Version — every Version of this Event
                        shares the same Square/PayPal business.
                    </flux:text>

                    <div class="space-y-4">
                        <flux:field>
                            <flux:label>Environment</flux:label>
                            <flux:select wire:model.live="payment_environment">
                                <flux:select.option value="sandbox">Sandbox</flux:select.option>
                                <flux:select.option value="production">Production</flux:select.option>
                            </flux:select>
                            <flux:error name="payment_environment" />
                        </flux:field>

                        <flux:callout variant="info" icon="information-circle">
                            <flux:callout.text>
                                Which environment's credential is actually used app-wide is a single deployment
                                setting (not chosen here) — this lets you prepare or review either one without
                                overwriting the other.
                            </flux:callout.text>
                        </flux:callout>

                        <flux:field>
                            <flux:label>Vendor</flux:label>
                            <flux:select wire:model="payment_vendor" placeholder="Not accepted">
                                <flux:select.option value="">Not accepted</flux:select.option>
                                <flux:select.option value="square">Square</flux:select.option>
                                <flux:select.option value="paypal">PayPal</flux:select.option>
                            </flux:select>
                            <flux:error name="payment_vendor" />
                        </flux:field>

                        <flux:field>
                            <flux:label>Account/Client ID/Location ID</flux:label>
                            <flux:input wire:model="payment_vendor_account_id" placeholder="Square location id, or PayPal Client ID" autocomplete="off" />
                            <flux:error name="payment_vendor_account_id" />
                        </flux:field>

                        {{-- The two secrets are masked text inputs, not type="password": this
                             page's inputs aren't in a <form>, so Safari treats the whole page
                             as one login form whenever a password input exists — autofilling
                             the user's email into "New File Label" and potentially their login
                             password into these secrets, overwriting the saved credential on
                             Save. Safari ignores autocomplete hints on password inputs. --}}
                        <flux:field>
                            <flux:label>API Secret/Access Token</flux:label>
                            <flux:input wire:model="payment_secret" type="text" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true" class:input="[-webkit-text-security:disc]" placeholder="{{ $payment_has_secret ? 'A secret is already saved — leave blank to keep it' : 'Square access token, or PayPal Client Secret' }}" />
                            <flux:error name="payment_secret" />
                        </flux:field>

                        <flux:field>
                            <flux:label>Webhook Signing Key/Signature Key</flux:label>
                            <flux:input wire:model="payment_webhook_signature_key" type="text" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true" class:input="[-webkit-text-security:disc]" placeholder="{{ $payment_has_webhook_signature_key ? 'A webhook key is already saved — leave blank to keep it' : 'Square webhook signature key, or PayPal Webhook ID' }}" />
                            <flux:error name="payment_webhook_signature_key" />
                        </flux:field>

                        <flux:button variant="primary" wire:click="saveEventEpaymentCredential">Save Vendor Credential</flux:button>
                    </div>
                </div>

                <div>
                    <flux:heading size="sm" class="mb-1">Accept Electronic Payment</flux:heading>
                    <flux:text size="sm" class="text-zinc-500 mb-4">Per-Version — decide separately for each season.</flux:text>

                    <div class="space-y-4">
                        <flux:checkbox
                            wire:model.live="epayment_teacher"
                            label="Teachers may pay their balance electronically"
                            description="Enables Pay Now on Candidate Detail and the group Pay for Selected action on the Version dashboard. Otherwise teachers settle by check."
                        />
                        @if ($epayment_teacher)
                            <div class="pl-7">
                                <flux:checkbox
                                    wire:model="online_payment_required"
                                    label="Online payment only — no checks"
                                    description="Teachers are told on their dashboard and Estimate Form that this event accepts online payment only. You can still record a check or purchase order for an exception."
                                />
                            </div>
                        @endif
                        <flux:checkbox
                            wire:model="epayment_student"
                            label="Teachers may let their students pay online"
                            description="Each teacher chooses on their registration dashboard whether their students can pay through StudentFolder.info. Student payments are optional and are credited toward the teacher's balance."
                        />

                        <flux:button variant="primary" wire:click="saveEpaymentFlags">Save E-Payment Settings</flux:button>
                    </div>
                </div>
            </div>
        </flux:tab.panel>

        {{-- Roles --}}
        <flux:tab.panel name="roles">
            <div class="mt-6 space-y-6 max-w-2xl">
                @foreach ($assignableRoles as $role)
                    <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4">
                        <flux:heading size="sm" class="mb-3">{{ $role }}</flux:heading>

                        @php $users = $roleAssignments->get($role); @endphp
                        @if ($users->isEmpty())
                            <flux:text size="sm" class="text-zinc-400">No one assigned.</flux:text>
                        @else
                            <div class="space-y-2">
                                @foreach ($users as $user)
                                    <div class="flex items-center justify-between gap-3">
                                        <div class="text-sm">
                                            {{ $user->name }} <span class="text-zinc-400">({{ $user->email }})</span>
                                            @if ($role === 'Rehearsal Manager' && $eventEnsembles->count() > 1)
                                                @php $scope = $rehearsalScopes->get($user->id, []); @endphp
                                                <flux:text size="sm" class="text-zinc-500">
                                                    @if ($scope === null)
                                                        All ensembles
                                                    @elseif ($scope === [])
                                                        No ensembles
                                                    @else
                                                        {{ $eventEnsembles->whereIn('id', $scope)->pluck('name')->join(', ') }}
                                                    @endif
                                                </flux:text>
                                            @endif
                                        </div>
                                        @if ($canManageRoles)
                                            <div class="flex items-center gap-1">
                                                @if ($role === 'Rehearsal Manager' && $eventEnsembles->count() > 1)
                                                    <flux:button
                                                        size="sm" variant="ghost" icon="musical-note"
                                                        type="button"
                                                        x-on:click="$wire.editRehearsalEnsembles({{ $user->id }}).then(() => $dispatch('modal-show', { name: 'rehearsal-ensembles-form' }))"
                                                    >
                                                        Edit ensembles
                                                    </flux:button>
                                                @endif
                                                @if ($role === 'Registration Manager')
                                                    <flux:button
                                                        size="sm" variant="ghost" icon="envelope"
                                                        type="button"
                                                        x-on:click="$wire.editMailToAddress({{ $user->id }}).then(() => $dispatch('modal-show', { name: 'mailto-address-form' }))"
                                                    >
                                                        Edit mail-to address
                                                    </flux:button>
                                                @endif
                                                <flux:button
                                                    size="sm" variant="ghost" icon="x-mark"
                                                    wire:click="revokeRole({{ $user->id }}, '{{ $role }}')"
                                                    wire:confirm="Remove {{ $user->name }} as {{ $role }}?"
                                                >
                                                    Remove
                                                </flux:button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach

                @if ($canManageRoles)
                    <div class="border border-zinc-200 dark:border-zinc-700 rounded-lg p-4 space-y-4">
                        <flux:heading size="sm">Assign a Role</flux:heading>

                        <flux:field>
                            <flux:label>Name</flux:label>
                            <div class="flex items-start gap-2">
                                <div class="flex-1">
                                    <flux:input
                                        wire:model.live.debounce.300ms="assign_search"
                                        placeholder="Search by name..."
                                        :disabled="$assign_user_id !== null"
                                    />
                                    <flux:error name="assign_user_id" />
                                </div>
                                @if ($assign_user_id !== null)
                                    <flux:button icon="x-mark" wire:click="clearAssignSelection" type="button" />
                                @endif
                            </div>
                        </flux:field>

                        @if ($assignSearchResults->isNotEmpty())
                            <div class="flex flex-col gap-2">
                                @foreach ($assignSearchResults as $user)
                                    <div class="flex items-center justify-between gap-4 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                        <div>
                                            <flux:text class="font-medium">{{ $user->name }}</flux:text>
                                            <flux:text size="sm" class="text-zinc-500">{{ $user->email }}</flux:text>
                                        </div>
                                        <flux:button size="sm" wire:click="selectAssignUser({{ $user->id }})">Select</flux:button>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <flux:field>
                            <flux:label>Role</flux:label>
                            <flux:select wire:model.live="assign_role">
                                <flux:select.option value="">— select role —</flux:select.option>
                                @foreach ($assignableRoles as $role)
                                    <flux:select.option value="{{ $role }}">{{ $role }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="assign_role" />
                        </flux:field>

                        @if ($assign_role === 'Rehearsal Manager' && $eventEnsembles->count() > 1)
                            <div class="space-y-3">
                                <flux:checkbox wire:model.live="assign_rehearsal_all" label="All ensembles" description="Includes any ensemble added later." />
                                @unless ($assign_rehearsal_all)
                                    <flux:checkbox.group wire:model="assign_rehearsal_ensemble_ids" label="Ensembles">
                                        @foreach ($eventEnsembles as $ensemble)
                                            <flux:checkbox value="{{ $ensemble->id }}" label="{{ $ensemble->name }}" />
                                        @endforeach
                                    </flux:checkbox.group>
                                @endunless
                                <flux:error name="assign_rehearsal_ensemble_ids" />
                            </div>
                        @endif

                        <flux:button variant="primary" wire:click="assignRole" :disabled="$assign_user_id === null || $assign_role === ''">
                            Assign Role
                        </flux:button>
                    </div>
                @endif
            </div>

            <flux:modal name="rehearsal-ensembles-form" class="md:w-[28rem]">
                <form wire:submit="saveRehearsalEnsembles" class="space-y-6">
                    <div>
                        <flux:heading size="lg">Ensembles for {{ $rehearsal_user_name }}</flux:heading>
                        <flux:subheading>The ensembles this Rehearsal Manager can see and manage.</flux:subheading>
                    </div>

                    <flux:checkbox wire:model.live="rehearsal_all" label="All ensembles" description="Includes any ensemble added later." />
                    @unless ($rehearsal_all)
                        <flux:checkbox.group wire:model="rehearsal_ensemble_ids" label="Ensembles">
                            @foreach ($eventEnsembles as $ensemble)
                                <flux:checkbox value="{{ $ensemble->id }}" label="{{ $ensemble->name }}" />
                            @endforeach
                        </flux:checkbox.group>
                    @endunless
                    <flux:error name="rehearsal_ensemble_ids" />

                    <div class="flex gap-2">
                        <flux:spacer />
                        <flux:modal.close>
                            <flux:button variant="ghost">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary">Save</flux:button>
                    </div>
                </form>
            </flux:modal>

            <flux:modal name="mailto-address-form" class="md:w-[28rem]">
                <form wire:submit="saveMailToAddress" class="space-y-6">
                    <div>
                        <flux:heading size="lg">Registration Manager Mail-To Address</flux:heading>
                        <flux:subheading>Printed on the Estimate Form's Mail-To page.</flux:subheading>
                    </div>

                    <flux:field>
                        <flux:label>Recipient name</flux:label>
                        <flux:input wire:model="mailto_recipient_name" />
                        <flux:error name="mailto_recipient_name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Organization / school line</flux:label>
                        <flux:input wire:model="mailto_organization_line" />
                        <flux:error name="mailto_organization_line" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Address line 1</flux:label>
                        <flux:input wire:model="mailto_address_line1" />
                        <flux:error name="mailto_address_line1" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Address line 2</flux:label>
                        <flux:input wire:model="mailto_address_line2" />
                        <flux:error name="mailto_address_line2" />
                    </flux:field>

                    <flux:field>
                        <flux:label>City</flux:label>
                        <flux:input wire:model="mailto_city" />
                        <flux:error name="mailto_city" />
                    </flux:field>

                    <div class="grid grid-cols-2 gap-3">
                        <flux:field>
                            <flux:label>State</flux:label>
                            <flux:select wire:model="mailto_geostate_id">
                                <flux:select.option value="">— select —</flux:select.option>
                                @foreach ($geostates as $geostate)
                                    <flux:select.option value="{{ $geostate->id }}">{{ $geostate->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="mailto_geostate_id" />
                        </flux:field>

                        <flux:field>
                            <flux:label>Zip</flux:label>
                            <flux:input wire:model="mailto_zip" />
                            <flux:error name="mailto_zip" />
                        </flux:field>
                    </div>

                    @if ($errors->any())
                        <flux:callout variant="danger" icon="exclamation-triangle">
                            <flux:callout.text>Please correct the errors above before saving.</flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="flex gap-2">
                        <flux:spacer />
                        <flux:modal.close>
                            <flux:button variant="ghost">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary">Save</flux:button>
                    </div>
                </form>
            </flux:modal>
        </flux:tab.panel>
    </flux:tab.group>
</div>
