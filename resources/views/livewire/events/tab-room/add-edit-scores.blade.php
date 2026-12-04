<div>
    {{-- Breadcrumb --}}
    <div class="flex items-center gap-2 mb-1 text-sm text-zinc-500">
        <a href="{{ route('events.show', $version->event) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">{{ $version->event->name }}</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <a href="{{ route('events.versions.tab-room.index', $version) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Tab Room</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <span>Add/Edit Scores</span>
    </div>

    <div class="mb-6">
        <flux:heading size="xl">Add/Edit Scores</flux:heading>
        <flux:text size="sm" class="text-zinc-500">{{ $version->name }} — review and update judge scores for a candidate</flux:text>
    </div>

    {{-- Filter by candidate id or name --}}
    <flux:card class="mb-4">
        <flux:heading size="lg" class="mb-2">Filter by candidate id or name</flux:heading>
        <form wire:submit="search" class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-end">
            <flux:field>
                <flux:label>Candidate Id</flux:label>
                <flux:input wire:model="candidateIdSearch" placeholder="e.g. 873504" />
            </flux:field>
            <flux:field>
                <flux:label>Candidate Last Name</flux:label>
                <flux:input wire:model="lastNameSearch" placeholder="e.g. Danner" />
            </flux:field>
            <div class="sm:col-span-2">
                <flux:button type="submit" variant="primary">Search</flux:button>
            </div>
        </form>

        @if (! empty($matches))
            <div class="mt-4 space-y-1">
                <flux:text size="sm" class="font-medium text-zinc-500">Multiple candidates matched — select one:</flux:text>
                @foreach ($matches as $match)
                    <button type="button" wire:click="selectCandidate({{ $match['id'] }})" class="block w-full text-left px-3 py-2 rounded-md text-sm hover:bg-zinc-100 dark:hover:bg-zinc-800">
                        {{ $match['name'] }} — {{ $match['voicePart'] }} — #{{ $match['id'] }}
                    </button>
                @endforeach
            </div>
        @endif
    </flux:card>

    @if ($candidate)
        @if (! $versionIsClosed && $candidateStatus->isCutoffResolved())
            <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4">
                <flux:callout.text>
                    This candidate has already been resolved by Ensemble Cut-offs ({{ $candidateStatus->label() }}). Changing their scores won't update that result — re-evaluate the
                    <flux:link href="{{ route('events.versions.tab-room.cutoffs', $version) }}" wire:navigate>score cut-offs</flux:link>
                    after saving.
                </flux:callout.text>
            </flux:callout>
        @endif

        {{-- Basic bio --}}
        <flux:card class="mb-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="space-y-1 text-sm">
                    <div><span class="text-zinc-500">Id:</span> <span class="font-medium">{{ $candidate->ref }}</span></div>
                    <div><span class="text-zinc-500">Name:</span> <span class="font-medium">{{ $candidate->student->user->name }}</span></div>
                    <div><span class="text-zinc-500">Teacher:</span> <span class="font-medium">{{ $candidate->teacher?->user?->name ?? '—' }}</span></div>
                    <div><span class="text-zinc-500">School:</span> <span class="font-medium">{{ $candidate->school?->name ?? '—' }}</span></div>
                    <div><span class="text-zinc-500">Voice Part:</span> <span class="font-medium">{{ $candidate->voicePart->name }}</span></div>
                    <div><span class="text-zinc-500">Status:</span> <flux:badge size="sm" color="zinc">{{ $candidateStatus->label() }}</flux:badge></div>
                </div>

                <div>
                    <flux:field>
                        <flux:label>Change voice part</flux:label>
                        <div class="flex gap-2">
                            <flux:select wire:model="newVoicePartId">
                                <flux:select.option value="">— select —</flux:select.option>
                                @foreach ($availableVoiceParts as $vp)
                                    <flux:select.option value="{{ $vp->id }}">{{ $vp->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            @if ($versionIsClosed)
                                <flux:button disabled>Change voice part</flux:button>
                            @else
                                <flux:modal.trigger name="change-voice-part">
                                    <flux:button>Change voice part</flux:button>
                                </flux:modal.trigger>
                            @endif
                        </div>
                        <flux:error name="newVoicePartId" />
                    </flux:field>

                    @if ($recordingsCanBeChanged)
                        <div class="mt-4">
                            @if ($versionIsClosed)
                                <flux:button disabled>Change Recordings</flux:button>
                            @else
                                <flux:button wire:click="openChangeRecordings">Change Recordings</flux:button>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </flux:card>

        {{-- Room selection --}}
        <flux:card class="mb-4">
            <flux:heading size="lg" class="mb-2">Current scores for room with (tolerance)</flux:heading>

            @if ($rooms->isEmpty())
                <flux:text size="sm" class="text-zinc-500">This candidate's voice part isn't assigned to any Room yet.</flux:text>
            @else
                <div class="flex flex-wrap gap-4 mb-3">
                    @foreach ($rooms as $room)
                        <label class="flex items-center gap-1.5 text-sm cursor-pointer">
                            <input type="radio" wire:click="selectRoom({{ $room->id }})" @checked($selectedRoom?->id === $room->id) name="room" class="text-zinc-800 focus:ring-zinc-800 dark:text-zinc-200">
                            {{ $room->name }} ({{ $room->tolerance ?? '—' }})
                        </label>
                    @endforeach
                </div>

                @if ($selectedRoom && $judgeSummary->isNotEmpty())
                    <flux:heading size="base" class="mb-2">Judge Summary Table</flux:heading>

                    @unless ($inTolerance)
                        <flux:callout variant="danger" icon="exclamation-triangle" class="mb-2">
                            <flux:callout.text>Scores are out of the room's {{ $selectedRoom->tolerance }}-point tolerance.</flux:callout.text>
                        </flux:callout>
                    @endunless

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm {{ $inTolerance ? '' : 'bg-red-50 dark:bg-red-950/30' }}">
                            <thead>
                                <tr>
                                    <th class="text-left px-2 py-1">Name</th>
                                    @foreach ($rubric as $category)
                                        @foreach ($category->scoreFactors as $factor)
                                            <th class="px-2 py-1 text-center text-xs text-zinc-500">{{ $factor->abbreviation }}</th>
                                        @endforeach
                                    @endforeach
                                    <th class="px-2 py-1 text-center">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($judgeSummary as $row)
                                    @php $rowScores = $roomScores->get($row['judge']->id, collect())->keyBy('score_factor_id'); @endphp
                                    <tr class="{{ $selectedJudge?->id === $row['judge']->id ? 'font-semibold' : '' }}">
                                        <td class="px-2 py-1">{{ $row['judge']->user->name }}</td>
                                        @foreach ($rubric as $category)
                                            @foreach ($category->scoreFactors as $factor)
                                                <td class="px-2 py-1 text-center">{{ $rowScores->get($factor->id)?->score ?? '—' }}</td>
                                            @endforeach
                                        @endforeach
                                        <td class="px-2 py-1 text-center font-medium">{{ $row['enteredCount'] > 0 ? $row['total'] : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </flux:card>

        @if ($selectedRoom && $showRecordings)
            {{-- Recordings: the same approved, rubric-matched set a judge in the selected Room hears. Play-only — not logged to judge analytics. --}}
            <flux:card class="mb-4">
                <flux:heading size="lg" class="mb-2">Recordings — {{ $selectedRoom->name }}</flux:heading>

                @if ($recordings->isEmpty())
                    <flux:text size="sm" class="text-zinc-500">No approved recordings for this Room's score categories.</flux:text>
                @else
                    <div @class(['grid grid-cols-1 gap-3', 'lg:grid-cols-2' => $recordings->count() > 1])>
                        @foreach ($recordings as $recording)
                            <div wire:key="tab-room-recording-{{ $recording->id }}">
                                <flux:text class="font-medium capitalize">{{ $recording->file_type }}</flux:text>
                                <{{ $mediaTag }} controls preload="metadata" class="w-full">
                                    <source src="{{ \Illuminate\Support\Facades\Storage::disk('s3')->temporaryUrl($recording->url, now()->addHour()) }}">
                                </{{ $mediaTag }}>
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        @endif

        @if ($selectedRoom)
            {{-- Judge selection + score form --}}
            <flux:card>
                <flux:heading size="lg" class="mb-2">Form for updating {{ $candidate->student->user->name }}'s scores</flux:heading>

                <div class="flex flex-wrap gap-4 mb-4">
                    @foreach ($roomJudgesOrdered as $judge)
                        <label class="flex items-center gap-1.5 text-sm cursor-pointer">
                            <input type="radio" wire:click="selectJudge({{ $judge->id }})" @checked($selectedJudge?->id === $judge->id) name="judge" class="text-zinc-800 focus:ring-zinc-800 dark:text-zinc-200">
                            {{ $judge->user->name }}
                        </label>
                    @endforeach
                </div>

                @if ($selectedJudge)
                    <flux:heading size="base" class="mb-2">Adjudication Form for: {{ $candidate->ref }}</flux:heading>
                    <flux:text size="sm" class="text-zinc-500 mb-3">Judge: {{ strtoupper($selectedJudge->user->name) }}</flux:text>

                    <form
                        wire:submit="save"
                        x-data="{
                            scores: @entangle('scores'),
                            multipliers: {{ \Illuminate\Support\Js::from($rubric->flatMap(fn ($category) => $category->scoreFactors)->pluck('multiplier', 'id')) }},
                            get total() {
                                let entries = Object.entries(this.scores).filter(([, v]) => v !== '' && v !== null && v !== undefined);
                                if (entries.length === 0) return '--';
                                return entries.reduce((sum, [factorId, value]) => sum + (Number(value) * Number(this.multipliers[factorId] ?? 1)), 0);
                            }
                        }"
                        class="space-y-4"
                    >
                        @foreach ($rubric as $category)
                            <fieldset class="border border-zinc-200 dark:border-zinc-700 rounded-md p-3">
                                <legend class="px-1 text-sm font-medium">{{ $category->description }}</legend>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    @foreach ($category->scoreFactors as $factor)
                                        <flux:field wire:key="score-field-{{ $selectedJudge->id }}-{{ $factor->id }}">
                                            <flux:label>{{ $factor->description }} ({{ $factor->abbreviation }})</flux:label>
                                            <flux:select wire:model.live="scores.{{ $factor->id }}">
                                                <flux:select.option value="">— select —</flux:select.option>
                                                @foreach ($factorOptions[$factor->id] as $option)
                                                    <flux:select.option value="{{ $option }}">{{ $option }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            <flux:error name="scores.{{ $factor->id }}" />
                                        </flux:field>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endforeach

                        <flux:text class="font-medium">Total: <span x-text="total"></span></flux:text>

                        @if ($errors->any())
                            <flux:callout variant="danger" icon="exclamation-triangle">
                                <flux:callout.text>Select a score for every factor before saving.</flux:callout.text>
                            </flux:callout>
                        @endif

                        <div class="flex flex-wrap items-center gap-3">
                            <flux:button type="submit" variant="primary" :disabled="$versionIsClosed">Save</flux:button>
                            @if ($versionIsClosed)
                                <flux:text size="sm" class="text-zinc-500">
                                    To change scores, the audition must be
                                    <flux:link href="{{ route('events.versions.tab-room.close', $version) }}" wire:navigate>reopened</flux:link>.
                                </flux:text>
                            @endif
                        </div>
                    </form>
                @endif
            </flux:card>
        @endif
    @endif

    {{-- Change voice part confirmation modal --}}
    <flux:modal name="change-voice-part" class="w-full max-w-md">
        <flux:heading size="lg" class="mb-4">Change Voice Part</flux:heading>

        <flux:callout variant="danger" icon="exclamation-triangle" class="mb-4">
            <flux:callout.text>
                NOTE: Changing voice parts after auditions have started will remove ALL previously entered scores and any non-relevant recordings for this candidate.
            </flux:callout.text>
        </flux:callout>

        @if ($candidate && $candidateHasRecordings)
            <div class="mb-4">
                @include('livewire.partials.voice-part-recording-question', ['model' => 'newVoicePartId', 'currentId' => $candidate->voice_part_id, 'names' => $availableVoiceParts->pluck('name', 'id')->all()])
            </div>
        @endif
        <flux:error name="newVoicePartId" class="mb-4" />

        <div class="flex justify-end gap-3">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button variant="danger" wire:click="changeVoicePart">Change voice part</flux:button>
        </div>
    </flux:modal>
    {{-- Change Recordings modal: Event staff replace teacher-approved recordings. --}}
    <flux:modal name="change-recordings" class="w-full max-w-2xl">
        <flux:heading size="lg" class="mb-4">Change Recordings{{ $candidate ? ' for '.$candidate->student->user->name : '' }}</flux:heading>

        <div class="space-y-6">
            <section>
                <flux:heading size="base" class="mb-2">Caveats</flux:heading>
                <div class="max-h-96 space-y-3 overflow-y-auto rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-base dark:border-zinc-700 dark:bg-zinc-900">
                    <flux:text size="lg">TheDirectorsRoom.com is built around an opinionated foundation that teachers are the ultimate and final decision-maker of their students' registration materials and only materials that the teacher has approved are allowed into the registration workflow.</flux:text>
                    <flux:text size="lg">The downside to this opinion is that teachers will occasionally submit materials which are incorrect, for example, a Soprano II recording on an Alto II voice part.</flux:text>
                    <flux:text size="lg">It is TheDirectorsRoom.com's opinion that it remains the teacher's responsibility and that the adjudicators must score the approved recordings according to the event rules.</flux:text>
                    <flux:text size="lg" class="font-semibold">HOWEVER:</flux:text>
                    <flux:text size="lg">If your event has an "Honest Mistakes" clause in its rules that allows Event staff to replace recordings as they are identified, please skip the rest of this and click the "I have read the caveats above" checkbox below this form.</flux:text>
                    <flux:text size="lg">If your event DOES NOT have an "Honest Mistakes" clause in the rules and you are replacing approved recordings under Event staff discretion without the general knowledge of your teachers because a teacher made an honest mistake, please note:</flux:text>
                    <ol class="list-decimal text-base space-y-2 pl-5 text-zinc-500 dark:text-zinc-400">
                        <li>There are no secrets. If you change approved recordings after the Final Teacher Change date, you will know it, the impacted teacher will know it, the judges in the appropriate rooms will know it and (if it also includes a voice part change) the judges in the receiving room will know it. Shortly, all teachers will know it.</li>
                        <li>If an adjudicator makes you aware of the mismatch and you replace the recording, you should expect that the same adjudicator has made a similar mistake but their student's adjudicators followed the stated rules and DIDN'T make you aware of the mismatch. You should fully anticipate that the first adjudicator will be on your doorstep after you've closed the events and posted the results demanding that their student receive the same benefit of file replacements. You'll then need to re-open the event, upload the new files, re-convene the appropriate judges, re-adjudicate the recording(s), and quite possibly change the resulting selection of students to your ensembles. This is especially likely where alternating scores are assigned to multiple ensembles.</li>
                        <li>If a teacher is a serial offender, you may find yourself with a significant task of file replacement.</li>
                        <li>It becomes your responsibility to upload the correct file.</li>
                        <li>You will set a precedent for succeeding events and event staff.</li>
                    </ol>
                </div>

                <flux:field variant="inline" class="mt-3">
                    <flux:checkbox wire:model="caveatsAcknowledged" />
                    <flux:label>I have read the caveats above.</flux:label>
                </flux:field>
                <flux:error name="caveatsAcknowledged" />
            </section>

            <section>
                <flux:heading size="base" class="mb-2">Upload</flux:heading>

                @if ($replaceableUploads->isEmpty())
                    <flux:text size="sm" class="text-zinc-500">This candidate has no teacher-approved recordings to replace.</flux:text>
                @else
                    <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4">
                        <flux:callout.text>
                            A replacement goes straight to the judges as teacher-approved. Every score already entered for that recording's category is removed, in every Room. The replaced file is kept.
                        </flux:callout.text>
                    </flux:callout>

                    <div class="space-y-4">
                        @foreach ($replaceableUploads as $upload)
                            <div wire:key="replace-recording-{{ $upload->id }}">
                                <flux:field>
                                    <flux:label class="capitalize">{{ $upload->versionUploadFile->name }}</flux:label>
                                    <flux:description>Current file: {{ $upload->original_filename ?? 'unknown' }}</flux:description>
                                    <flux:input type="file" wire:model="replacementFiles.{{ $upload->id }}" accept="{{ collect(explode(',', $recordingExtensions))->map(fn ($ext) => '.'.$ext)->implode(',') }}" />
                                    <flux:error name="replacementFiles.{{ $upload->id }}" />
                                </flux:field>
                                <div wire:loading wire:target="replacementFiles.{{ $upload->id }}" class="mt-1">
                                    <flux:text size="sm" class="text-zinc-500">Uploading…</flux:text>
                                </div>
                                @if (isset($replacementWarnings[$upload->id]))
                                    <flux:callout variant="warning" icon="exclamation-triangle" class="mt-2">
                                        <flux:callout.text>{{ $replacementWarnings[$upload->id] }} You can still upload it.</flux:callout.text>
                                    </flux:callout>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
                <flux:error name="replacementFiles" class="mt-2" />
            </section>
        </div>

        <div class="mt-6 flex justify-end gap-3">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            @if ($replaceableUploads->isNotEmpty())
                <flux:button variant="danger" wire:click="replaceRecordings" wire:loading.attr="disabled" wire:target="replacementFiles,replaceRecordings" x-bind:disabled="!$wire.caveatsAcknowledged">Upload</flux:button>
            @endif
        </div>
    </flux:modal>
</div>
