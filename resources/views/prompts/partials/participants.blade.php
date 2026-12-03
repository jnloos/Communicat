@use('App\Discussion\Support\PersonaLines')
=== PARTICIPANTS (reference tokens) ===
@foreach ($experts as $participant)
- {{ $participant->name }} [{{ $project->promptIdOf($participant) }}]{{ PersonaLines::for($project, $participant)->rosterLabel() }}
@endforeach
