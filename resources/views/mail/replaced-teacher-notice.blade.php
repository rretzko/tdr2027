<x-mail::message>
# Are you still teaching at {{ $schoolTeacher->school->name }}?

Hi {{ $replacedTeacher->user->first_name }},

{{ $schoolTeacher->teacher->user->first_name }} {{ $schoolTeacher->teacher->user->last_name }} has told TheDirectorsRoom.com that they replaced you at **{{ $schoolTeacher->school->name }}**.

If that's right, you don't need to do anything. Your current students at {{ $schoolTeacher->school->name }} will move to them on **{{ $transferDate->format('F j, Y') }}**.

If you still teach there, let us know before then and nothing will move until we've checked.

<x-mail::button :url="$objectionUrl">
I still teach here
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
