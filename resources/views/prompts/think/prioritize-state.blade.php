{{-- What an agent sees before it is asked for its thought and its urgency: its
     persona, the topic, the participants and the memory. Included by
     think/prioritize, which appends its TASK. $showShortTerm (default true)
     leaves the agent's short-term memory out when set to false. --}}
@include('prompts.partials.persona', ['expert' => $expert, 'project' => $project])

@include('prompts.partials.project', ['project' => $project])

@include('prompts.partials.participants', ['experts' => $experts, 'project' => $project])

@include('prompts.partials.memory', ['memory' => $memory, 'showShortTerm' => $showShortTerm ?? true])
