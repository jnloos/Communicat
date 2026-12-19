<?php

/*
|--------------------------------------------------------------------------
| Projects: create, edit, contributors dialog
|--------------------------------------------------------------------------
*/

return [
    'page_title' => 'Projects',

    'groups' => [
        'ai_pipeline' => 'AI Pipeline',
        'attributes' => 'Attributes',
        'reduction' => 'Reduction',
    ],

    'providers' => [
        'openai' => 'OpenAI',
        'anthropic' => 'Anthropic',
        'gemini' => 'Google Gemini',
        'omniroute' => 'OmniRoute',
    ],

    'fields' => [
        'title_help' => 'Enter a concise and recognizable project title.',
        'description_help' => 'The topic the experts discuss. Keep it short and concrete, they read it verbatim.',
        'provider' => 'Provider',
        'provider_help' => 'Determines which models you can choose from. Only the model is stored.',
        'pipeline' => 'Pipeline',
        'model' => 'Model',
        'model_help' => 'Every agent in this project runs on this one model.',
        'summarize_threshold' => 'Summarization threshold',
        'summarize_threshold_help' => 'Once this many messages are still unsummarized, the summarization runs.',
        'summarize_oldest' => 'Messages to summarize',
        'summarize_oldest_help' => 'That many of the oldest messages then move into the long-term memory; it must be smaller than the threshold.',
        'attribute_visibility_locked' => 'The discussion has already started: the attribute visibility can no longer be changed.',
        'description_locked' => 'The discussion has already started: the description is its topic and can no longer be changed.',
        'run_started_help' => 'The discussion has already started. A change is recorded in the run_config snapshot with the turn number.',
    ],

    'attribute_visibility' => [
        'none' => 'Not shown',
        'own' => 'Only itself',
        'all' => 'Everyone',
    ],

    'attributes' => [
        'shown_to' => ':name: shown to',
        'intro' => 'What the prompts reveal of each attribute.',
        'none_defined' => 'No attributes are defined yet. Admins define them under :link.',
        'settings_link' => 'Settings → Attributes',
    ],

    'create' => [
        'heading' => 'Create Project',
        'subheading' => 'Set the topic the experts will discuss.',
        'submit' => 'Create project',
        'study_mode' => 'Study mode: only the study creates projects (study:plan).',
    ],

    'edit' => [
        'heading' => 'Edit Project',
        'subheading' => 'Changes apply to the next expert turn.',
        'submit' => 'Update Project',
        'delete' => 'Delete Project',
    ],

    'contributors' => [
        'heading' => 'Choose Contributors',
        'subheading' => 'Pick up to one expert and invite other users.|Pick up to :count experts and invite other users.',
        'tab_experts' => 'Experts',
        'tab_users' => 'Users',
        'limit_reached' => 'Limit reached: at most one expert per project.|Limit reached: at most :count experts per project.',
        'limit_warning' => 'At most one expert per project.|At most :count experts per project.',
        'seated_heading' => 'Seats',
        'seated_count' => ':count of :max taken',
        'seat' => 'Seat :seat',
        'seated_empty' => 'No expert seated yet. Pick experts below; seats are filled in the order you pick.',
        'available_heading' => 'Other experts',
        'no_expert_matches' => 'No experts match the current filters.',
        'search_users' => 'Search users by name or email...',
        'no_user_matches' => 'No users match the current filters.',
    ],
];
