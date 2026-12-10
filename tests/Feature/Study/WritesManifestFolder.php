<?php

namespace Tests\Feature\Study;

use Illuminate\Support\Facades\File;

/** A manifest JSON as a study folder under a temporary manifest root, where study:replace reads it. */
trait WritesManifestFolder
{
    protected function manifestFolder(string $json): void
    {
        $root = sys_get_temp_dir().'/manifests-'.uniqid();
        $data = json_decode($json, true);
        $names = array_intersect_key($data, array_flip(['subgroups', 'first_names', 'last_names', 'excluded_full_names']));
        $dir = "{$root}/{$data['study']}";

        File::ensureDirectoryExists("{$dir}/scenarios");
        File::put("{$dir}/study.json", json_encode(array_diff_key($data, $names + ['scenarios' => true])));
        File::put("{$dir}/names.json", json_encode($names));
        foreach ($data['scenarios'] as $scenario) {
            File::put(sprintf('%s/scenarios/s%02d.json', $dir, $scenario['id']), json_encode($scenario));
        }

        config(['study.manifest_root' => $root]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
    }
}
