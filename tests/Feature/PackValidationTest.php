<?php

namespace Tests\Feature;

use App\Domain\Pack\GuardExpressionValidator;
use App\Domain\Pack\PackLoader;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\PackValidationException;
use App\Domain\Pack\ValidationResult;
use FilesystemIterator;
use Illuminate\Support\Facades\Artisan;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class PackValidationTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        foreach ($this->tempFiles as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }

        $this->tempDirs = [];
        $this->tempFiles = [];

        parent::tearDown();
    }

    public function test_valid_fixture_pack_passes_with_expected_manifest_and_checksum(): void
    {
        $result = $this->validate($this->fixturePath());
        $dump = json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE);

        $this->assertTrue($result->isValid(), "Unexpected errors: {$dump}");
        $this->assertSame([], $result->warnings);

        $manifest = $result->requireManifest();
        $this->assertSame('MOLD', $manifest->packId);
        $this->assertSame('模具行业包', $manifest->name);
        $this->assertSame('1.0.0', $manifest->version);
        $this->assertSame('>=1.0.0 <2.0.0', $manifest->coreVersionRange);
        $this->assertSame(['key' => 'mold_no', 'label' => '模具编号', 'entity' => 'mold_project'], $manifest->mainObject);
        $this->assertSame(
            ['tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1],
            $manifest->counts,
        );
        $this->assertSame('postgres16', $manifest->schemaCompat);
        $this->assertNull($manifest->signature);
        $this->assertSame(realpath($this->fixturePath()), $manifest->directory);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manifest->manifestChecksum);
        $this->assertSame($manifest->manifestChecksum, $manifest->checksum());
        $this->assertSame($manifest->manifestChecksum, hash('sha256', $manifest->canonicalJson()));
        $this->assertArrayNotHasKey('signature', $manifest->document());
        $this->assertCount(1, $manifest->entities());
        $this->assertCount(2, $manifest->roles());
        $this->assertCount(1, $manifest->forms());
        $this->assertCount(2, $manifest->automations());
        $this->assertCount(1, $manifest->agents());
        $this->assertCount(1, $manifest->dashboards());
        $this->assertCount(1, $manifest->dictionaries());
        $this->assertCount(1, $manifest->codingRules());
        $this->assertCount(3, $manifest->pokaYoke());
        $this->assertSame('mold_project', $manifest->states()['main_entity']);
        $this->assertCount(1, $manifest->migrations);

        $loaded = $this->app->make(PackLoader::class)->load($this->fixturePath());
        $this->assertSame($manifest->manifestChecksum, $loaded->manifestChecksum);
    }

    public function test_checksum_is_stable_across_key_order_whitespace_comments_and_signature(): void
    {
        $base = $this->validate($this->fixturePath())->requireManifest();
        $copy = $this->copyPack();

        file_put_contents($copy.'/manifest.yaml', <<<'YAML'
# leading comment; keys are deliberately reordered
version: 1.0.0
pack_id: MOLD
name: 模具行业包
core_version: ">=1.0.0 <2.0.0"

# signature is excluded from the canonical document
signature: null
schema_compat: postgres16
capabilities_required:
  - approval
  - notification
  - dictionary
  - coding_rule
  - state_machine
  - dashboard
  - agent
  - attachment
entrypoints:
  poka_yoke: poka_yoke.yaml   # trailing comment
  coding_rules: coding_rules.yaml
  dictionaries: dictionaries.yaml
  dashboards: dashboards.yaml
  agents: agents.yaml
  automations: automations.yaml
  forms: forms.yaml
  roles: roles.yaml
  states: states.yaml
  entities: entities.yaml
counts:
  dashboards: 1
  agents: 1
  automations: 2
  forms: 1
  roles: 2
  tables: 1
main_object:
  entity: mold_project
  label: 模具编号
  key: mold_no
description: 模具制造行业基础包
YAML);

        $entities = Yaml::parseFile($copy.'/entities.yaml');
        $entities['entities'][0] = array_reverse($entities['entities'][0], true);
        $entities['entities'][0]['fields'] = array_map(
            static fn (mixed $field): mixed => is_array($field) ? array_reverse($field, true) : $field,
            $entities['entities'][0]['fields'],
        );
        $entities['entities'] = array_map(
            static fn (mixed $entity): mixed => is_array($entity) ? array_reverse($entity, true) : $entity,
            $entities['entities'],
        );
        file_put_contents($copy.'/entities.yaml', "# reordered entity keys\n".Yaml::dump($entities, 8, 2));

        $reordered = $this->validate($copy);
        $this->assertTrue($reordered->isValid(), json_encode($reordered->toArray()['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame($base->manifestChecksum, $reordered->requireManifest()->manifestChecksum);

        $signedCopy = $this->copyPack();
        $this->updateYaml($signedCopy, 'manifest.yaml', static function (array $manifest): array {
            $manifest['signature'] = 'sig-abc';

            return $manifest;
        });
        $signed = $this->validate($signedCopy);
        $this->assertTrue($signed->isValid());
        $this->assertSame('sig-abc', $signed->requireManifest()->signature);
        $this->assertSame($base->manifestChecksum, $signed->requireManifest()->manifestChecksum);

        $changedCopy = $this->copyPack();
        $this->updateYaml($changedCopy, 'manifest.yaml', static function (array $manifest): array {
            $manifest['name'] = '模具行业包升级';

            return $manifest;
        });
        $changed = $this->validate($changedCopy)->requireManifest();
        $this->assertNotSame($base->manifestChecksum, $changed->manifestChecksum);

        $this->assertSame(
            PackManifest::checksumFor(['b' => 1, 'a' => ['y' => true, 'x' => [1, 2]]]),
            PackManifest::checksumFor(['a' => ['x' => [1, 2], 'y' => true], 'b' => 1]),
        );
        $this->assertNotSame(
            PackManifest::checksumFor(['a' => [1, 2]]),
            PackManifest::checksumFor(['a' => [2, 1]]),
        );
    }

    public function test_path_traversal_absolute_and_symlink_escapes_are_rejected(): void
    {
        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['roles'] = '../outside.yaml';

                return $manifest;
            });
        });

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['roles'] = '/etc/passwd';

                return $manifest;
            });
        });

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['roles'] = 'sub/../../outside.yaml';

                return $manifest;
            });
        });

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $outside = tempnam(sys_get_temp_dir(), 'ai-pack-outside-');
            $this->assertIsString($outside);
            file_put_contents($outside, "roles: []\n");
            $this->tempFiles[] = $outside;
            symlink($outside, $dir.'/linked.yaml');

            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['roles'] = 'linked.yaml';

                return $manifest;
            });
        });

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['entrypoints']['roles'] = '../outside.yaml';

            return $manifest;
        });

        try {
            $this->app->make(PackLoader::class)->load($dir);
            $this->fail('Expected loader to throw PackValidationException.');
        } catch (PackValidationException $exception) {
            $this->assertContains('PK-PATH-001', $exception->result->errorCodes());
        }
    }

    public function test_malformed_yaml_reports_sanitized_error_without_raw_exception(): void
    {
        $dir = $this->copyPack();
        file_put_contents($dir.'/entities.yaml', "entities:\n  - key: [unclosed\n");

        $result = $this->validate($dir);
        $this->assertFalse($result->isValid());
        $this->assertContains('PK-FILE-002', $result->errorCodes());
        $this->assertNull($result->manifest);
        $message = $result->errors[0]->message;
        $this->assertStringContainsString('Malformed YAML', $message);
        $this->assertStringNotContainsString('Symfony', $message);
        $this->assertStringNotContainsString('ParseException', $message);
        $this->assertStringNotContainsString('#0 ', $message);

        $exit = Artisan::call('pack:validate', ['path' => $dir, '--json' => true]);
        $this->assertSame(1, $exit);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($payload['valid']);
        $this->assertSame('PK-FILE-002', $payload['errors'][0]['code']);
        $this->assertStringNotContainsString('ParseException', $payload['errors'][0]['message']);
    }

    public function test_missing_and_broken_files_and_entrypoints_are_reported(): void
    {
        $this->assertInvalidCode('PK-FILE-001', fn (string $dir) => unlink($dir.'/manifest.yaml'));
        $this->assertInvalidCode('PK-FILE-001', fn (string $dir) => unlink($dir.'/roles.yaml'));
        $this->assertInvalidCode('PK-FILE-002', function (string $dir): void {
            file_put_contents($dir.'/entities.php', "<?php return [];\n");
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['entities'] = 'entities.php';

                return $manifest;
            });
        });
        $this->assertInvalidCode('PK-FILE-002', function (string $dir): void {
            file_put_contents($dir.'/entities.json', '{"entities": [');
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['entities'] = 'entities.json';

                return $manifest;
            });
        });
        $this->assertInvalidCode('PK-MANIFEST-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                unset($manifest['entrypoints']);

                return $manifest;
            });
        });
        $this->assertInvalidCode('PK-MANIFEST-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['entrypoints']['mystery'] = 'mystery.yaml';

                return $manifest;
            });
        });
        $this->assertInvalidCode('PK-MANIFEST-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['unexpected_key'] = true;

                return $manifest;
            });
        });

        $result = $this->validate('/tmp/ai-pack-does-not-exist-'.bin2hex(random_bytes(4)));
        $this->assertContains('PK-FILE-001', $result->errorCodes());

        $exit = Artisan::call('pack:validate', ['path' => '/tmp/ai-pack-does-not-exist', '--json' => true]);
        $this->assertSame(1, $exit);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('PK-FILE-001', $payload['errors'][0]['code']);
    }

    public function test_optional_files_are_absent_gracefully(): void
    {
        $dir = $this->copyPack();

        unlink($dir.'/dashboards.yaml');
        unlink($dir.'/poka_yoke.yaml');
        $this->removeDirectory($dir.'/migrations');
        $this->removeDirectory($dir.'/agents');

        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            unset($manifest['entrypoints']['dashboards'], $manifest['entrypoints']['poka_yoke']);
            $manifest['counts'] = [
                'tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1,
            ];

            return $manifest;
        });
        $this->updateYaml($dir, 'agents.yaml', function (array $agents): array {
            unset($agents['agents'][0]['output_schema'], $agents['agents'][0]['prompt']);

            return $agents;
        });

        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $result->warnings);
        $manifest = $result->requireManifest();
        $this->assertSame([], $manifest->migrations);
        $this->assertSame([], $manifest->dashboards());
        $this->assertSame([], $manifest->pokaYoke());
    }

    public function test_missing_agent_asset_is_a_warning_and_count_mismatch_warns(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'agents.yaml', function (array $agents): array {
            $agents['agents'][0]['prompt'] = 'agents/missing.md';

            return $agents;
        });
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid());
        $this->assertContains('PK-W-AGENT-ASSET', array_map(static fn ($w): string => $w->code, $result->warnings));

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['counts']['tables'] = 9;

            return $manifest;
        });
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid());
        $this->assertContains('PK-W-COUNT', array_map(static fn ($w): string => $w->code, $result->warnings));
        $this->assertSame(1, $result->requireManifest()->counts['tables']);
    }

    public function test_manifest_identifier_version_and_main_object_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['pack_id'] = 'mold-pack';

                return $manifest;
            });
        }, 'manifest.pack_id');

        $this->assertInvalidCode('PK-003', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['version'] = '1.0';

                return $manifest;
            });
        }, 'manifest.version');

        $this->assertInvalidCode('PK-003', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['core_version'] = '>=2.0.0 <3.0.0';

                return $manifest;
            });
        }, 'manifest.core_version');

        $this->assertInvalidCode('PK-003', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['core_version'] = 'not a constraint !!';

                return $manifest;
            });
        }, 'manifest.core_version');

        $this->assertInvalidCode('PK-003', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['capabilities_required'][] = 'warp_drive';

                return $manifest;
            });
        }, 'manifest.capabilities_required');

        $this->assertInvalidCode('PK-003', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['schema_compat'] = 'mysql8';

                return $manifest;
            });
        }, 'manifest.schema_compat');

        $this->assertInvalidCode('PK-004', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                unset($manifest['main_object']);

                return $manifest;
            });
        }, 'manifest.main_object');

        $this->assertInvalidCode('PK-004', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['main_object']['entity'] = 'ghost_entity';

                return $manifest;
            });
        }, 'manifest.main_object.entity');

        $this->assertInvalidCode('PK-004', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['main_object']['key'] = 'name';

                return $manifest;
            });
        }, 'manifest.main_object.key');

        $this->assertInvalidCode('PK-004', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['main_object']['key'] = 'no_such_field';

                return $manifest;
            });
        }, 'manifest.main_object.key');

        $this->assertInvalidCode('PK-MANIFEST-001', function (string $dir): void {
            $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
                $manifest['counts']['tables'] = 'one';

                return $manifest;
            });
        }, 'manifest.counts.tables');
    }

    public function test_validation_aggregates_all_errors_instead_of_stopping_at_first(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['pack_id'] = 'bad';
            $manifest['version'] = '1.0';
            unset($manifest['main_object']);

            return $manifest;
        });

        $result = $this->validate($dir);
        $codes = $result->errorCodes();
        $this->assertContains('PK-001', $codes);
        $this->assertContains('PK-003', $codes);
        $this->assertContains('PK-004', $codes);
        $this->assertGreaterThanOrEqual(3, count($result->errors));
    }

    public function test_entity_field_index_and_unique_key_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['key'] = 'MoldProject';

                return $doc;
            });
        });

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['code'] = 'X1';

                return $doc;
            });
        }, 'entities[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][] = $doc['entities'][0];

                return $doc;
            });
        }, 'entities[1].key');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][] = $doc['entities'][0]['fields'][0];

                return $doc;
            });
        }, 'entities[0].fields');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['table_name'] = str_repeat('a', 59);

                return $doc;
            });
        }, 'entities[0].table_name');

        $this->assertInvalidCode('PK-005', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $extra = $doc['entities'][0];
                $extra['key'] = 'mold_other';
                $extra['code'] = 'D2';
                $doc['entities'][] = $extra;

                return $doc;
            });
        }, 'entities[1].table_name');

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][7]['type'] = 'sql_type';

                return $doc;
            });
        }, 'entities[0].fields[7].type');

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][] = ['key' => 'tenant_id', 'type' => 'bigint'];

                return $doc;
            });
        });

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                unset($doc['entities'][0]['fields'][6]['precision']);

                return $doc;
            });
        }, 'entities[0].fields[6].precision');

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][12]['unique'] = true;

                return $doc;
            });
        }, 'entities[0].fields[12].unique');

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][1]['length'] = 0;

                return $doc;
            });
        }, 'entities[0].fields[1].length');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][10]['key'] = 'Bad-Key';

                return $doc;
            });
        }, 'entities[0].fields[10].key');

        $this->assertInvalidCode('PK-006', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][5]['ref'] = 'ghost_entity';

                return $doc;
            });
        }, 'entities[0].fields[5].ref');

        $this->assertInvalidCode('PK-CODING-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][0]['coding_rule'] = 'ghost_rule';

                return $doc;
            });
        }, 'entities[0].fields[0].coding_rule');

        $this->assertInvalidCode('PK-008', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['indexes'][0]['columns'] = ['status', 'ghost_column'];

                return $doc;
            });
        }, 'entities[0].indexes[0].columns[1]');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['indexes'][0]['name'] = 'Bad Name';

                return $doc;
            });
        }, 'entities[0].indexes[0].name');

        $this->assertInvalidCode('PK-008', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['indexes'][0]['columns'] = [];

                return $doc;
            });
        }, 'entities[0].indexes[0].columns');

        $this->assertInvalidCode('PK-009', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['unique_keys'][0]['columns'] = ['ghost_column'];

                return $doc;
            });
        }, 'entities[0].unique_keys[0].columns[0]');

        $this->assertInvalidCode('PK-009', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['unique_keys'] = [['columns' => []]];

                return $doc;
            });
        }, 'entities[0].unique_keys[0].columns');

        $this->assertInvalidCode('PK-007', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['primary_key'] = 'ghost_id';

                return $doc;
            });
        }, 'entities[0].primary_key');

        $this->assertInvalidCode('PK-007', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'] = [];

                return $doc;
            });
        }, 'entities[0].fields');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['validations'][0]['expr'] = 'amount >= 0; drop table x';

                return $doc;
            });
        }, 'entities[0].validations[0].expr');
    }

    public function test_dictionary_and_enum_errors(): void
    {
        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][2]['dictionary'] = 'MOLD.ghost_status';

                return $doc;
            });
        }, 'entities[0].fields[2].dictionary');

        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                unset($doc['entities'][0]['fields'][3]['values']);

                return $doc;
            });
        }, 'entities[0].fields[3]');

        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'dictionaries.yaml', function (array $doc): array {
                $doc['dictionaries'][0]['code'] = 'OTHER.project_status';

                return $doc;
            });
        }, 'dictionaries[0].code');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'dictionaries.yaml', function (array $doc): array {
                $doc['dictionaries'][0]['code'] = 'MOLD-project-status';

                return $doc;
            });
        }, 'dictionaries[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
                $doc['entities'][0]['fields'][3]['values'] = ['low', 'low'];

                return $doc;
            });
        }, 'entities[0].fields[3].values[1]');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'dictionaries.yaml', function (array $doc): array {
                $doc['dictionaries'][0]['items'][] = $doc['dictionaries'][0]['items'][0];

                return $doc;
            });
        }, 'dictionaries[0].items[6].code');
    }

    public function test_state_machine_errors(): void
    {
        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                unset($doc['initial']);

                return $doc;
            });
        }, 'states.initial');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['states'][0]['initial'] = true;
                $doc['states'][1]['initial'] = true;

                return $doc;
            });
        }, 'states.initial');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['initial'] = 'ghost_state';

                return $doc;
            });
        }, 'states.initial');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                foreach ($doc['states'] as &$state) {
                    unset($state['is_terminal']);
                }
                unset($state);

                return $doc;
            });
        }, 'states.states');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['states'][] = $doc['states'][0];

                return $doc;
            });
        }, 'states.states[6].code');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['to'] = 'ghost_state';

                return $doc;
            });
        }, 'states.transitions[0].to');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['from'] = ['ghost_state'];

                return $doc;
            });
        }, 'states.transitions[0].from[0]');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][] = $doc['transitions'][0];

                return $doc;
            });
        }, 'states.transitions[7].code');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                unset($doc['transitions'][4]['requires_approval']);

                return $doc;
            });
        }, 'states.transitions[4].to');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['guard'] = '1; DROP TABLE users';

                return $doc;
            });
        }, 'states.transitions[0].guard');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['guard'] = 'sleep(10)';

                return $doc;
            });
        }, 'states.transitions[0].guard');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['guard'] = 'ghost_guard';

                return $doc;
            });
        }, 'states.transitions[0].guard');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['actions'] = ['not_a_prefixed_action'];

                return $doc;
            });
        }, 'states.transitions[0].actions[0]');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][4]['requires_approval'] = 'yes';

                return $doc;
            });
        }, 'states.transitions[4].requires_approval');

        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['states'][] = ['code' => 'ghost_state', 'label' => '幽灵'];

                return $doc;
            });
        }, 'states.states[6].code');

        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'dictionaries.yaml', function (array $doc): array {
                $doc['dictionaries'][0]['items'] = array_values(array_filter(
                    $doc['dictionaries'][0]['items'],
                    static fn (array $item): bool => $item['code'] !== 'paused',
                ));

                return $doc;
            });
        }, 'states.states[3].code');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['status_field'] = 'ghost_field';

                return $doc;
            });
        }, 'states.status_field');

        $this->assertInvalidCode('PK-010', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['status_field'] = 'name';

                return $doc;
            });
        }, 'states.status_field');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['main_entity'] = 'mold_other';

                return $doc;
            });
        }, 'states.main_entity');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['trigger'] = 'automation:A9';

                return $doc;
            });
        }, 'states.transitions[0].trigger');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][2]['trigger'] = 'form:F9';

                return $doc;
            });
        }, 'states.transitions[2].trigger');

        $this->assertInvalidCode('PK-011', function (string $dir): void {
            $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
                $doc['transitions'][0]['trigger'] = 'telepathy:now';

                return $doc;
            });
        }, 'states.transitions[0].trigger');
    }

    public function test_role_and_form_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['code'] = 'ROLE1';

                return $doc;
            });
        }, 'roles[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][] = $doc['roles'][0];

                return $doc;
            });
        }, 'roles[2].code');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['archetype'] = 'wizard';

                return $doc;
            });
        }, 'roles[0].archetype');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['entries'] = ['desktop'];

                return $doc;
            });
        }, 'roles[0].entries[0]');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['permissions']['entities']['ghost_entity'] = ['read'];

                return $doc;
            });
        }, 'roles[0].permissions.entities.ghost_entity');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['permissions']['entities']['mold_project'] = ['read', 'fly'];

                return $doc;
            });
        }, 'roles[0].permissions.entities.mold_project[1]');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['permissions']['forms'] = ['F9'];

                return $doc;
            });
        }, 'roles[0].permissions.forms[0]');

        $this->assertInvalidCode('PK-012', function (string $dir): void {
            $this->updateYaml($dir, 'roles.yaml', function (array $doc): array {
                $doc['roles'][0]['permissions']['actions'] = ['badaction'];

                return $doc;
            });
        }, 'roles[0].permissions.actions[0]');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['code'] = 'FORM1';

                return $doc;
            });
        }, 'forms[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][] = $doc['forms'][0];

                return $doc;
            });
        }, 'forms[1].code');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['entity'] = 'ghost_entity';

                return $doc;
            });
        }, 'forms[0].entity');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['sections'][0]['fields'][] = 'ghost_field';

                return $doc;
            });
        }, 'forms[0].sections[0].fields[7]');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['roles'] = ['R1', 'R9'];

                return $doc;
            });
        }, 'forms[0].roles[1]');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['actions'][0]['on_success'] = 'automation:A9';

                return $doc;
            });
        }, 'forms[0].actions[0].on_success');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['actions'][0]['on_success'] = 'form:F9';

                return $doc;
            });
        }, 'forms[0].actions[0].on_success');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['submit_api'] = 'https://evil.example/collect';

                return $doc;
            });
        }, 'forms[0].submit_api');

        $this->assertInvalidCode('PK-013', function (string $dir): void {
            $this->updateYaml($dir, 'forms.yaml', function (array $doc): array {
                $doc['forms'][0]['validations'][0]['field'] = 'ghost_field';

                return $doc;
            });
        }, 'forms[0].validations[0].field');
    }

    public function test_automation_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['code'] = 'AUTO1';

                return $doc;
            });
        }, 'automations[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][] = $doc['automations'][0];

                return $doc;
            });
        }, 'automations[2].code');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['trigger']['type'] = 'cron';

                return $doc;
            });
        }, 'automations[0].trigger.type');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['trigger']['event'] = 'ghost_entity.created';

                return $doc;
            });
        }, 'automations[0].trigger.event');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][1]['trigger']['cron'] = '* *';

                return $doc;
            });
        }, 'automations[1].trigger.cron');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][1]['actions'][0]['type'] = 'ghost_action';

                return $doc;
            });
        }, 'automations[1].actions[0].type');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][1]['actions'][] = ['type' => 'call_webhook', 'url' => 'https://example.com'];

                return $doc;
            });
        }, 'automations[1].actions[1].type');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][1]['actions'][0]['sql'] = 'select 1';

                return $doc;
            });
        }, 'automations[1].actions[0].sql');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['actions'][0]['action'] = 'ghost_transition';

                return $doc;
            });
        }, 'automations[0].actions[0].action');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['actions'][2]['recipients'] = ['R9'];

                return $doc;
            });
        }, 'automations[0].actions[2].recipients[0]');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['actions'][3]['agent'] = 'G9';

                return $doc;
            });
        }, 'automations[0].actions[3].agent');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['actions'][4]['field'] = 'mold_no';

                return $doc;
            });
        }, 'automations[0].actions[4].field');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['actions'][4]['field'] = 'ghost_field';

                return $doc;
            });
        }, 'automations[0].actions[4].field');

        $this->assertInvalidCode('PK-014', function (string $dir): void {
            $this->updateYaml($dir, 'automations.yaml', function (array $doc): array {
                $doc['automations'][0]['conditions'] = ["status == 'x'; DROP TABLE users"];

                return $doc;
            });
        }, 'automations[0].conditions[0]');
    }

    public function test_agent_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['code'] = 'AGENT1';

                return $doc;
            });
        }, 'agents[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][] = $doc['agents'][0];

                return $doc;
            });
        }, 'agents[1].code');

        $this->assertInvalidCode('PK-015', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['read'][] = 'ghost_entity';

                return $doc;
            });
        }, 'agents[0].read[1]');

        $this->assertInvalidCode('PK-015', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['prompt'] = '../outside.md';

                return $doc;
            });
        }, 'agents[0].prompt');

        $this->assertInvalidCode('PK-015', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['human_gate'] = ['Approve!'];

                return $doc;
            });
        }, 'agents[0].human_gate[0]');

        $this->assertInvalidCode('PK-015', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['sql'] = 'select * from core.sys_user';

                return $doc;
            });
        }, 'agents[0].sql');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'delete_record';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'update_status';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'update_quantity';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'update_approvals';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'update_ghost_field';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_fields'][] = 'mold_project.name';

                return $doc;
            });
        }, 'agents[0].write_fields[1]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_fields'][] = 'mold_project.ghost_field';

                return $doc;
            });
        }, 'agents[0].write_fields[1]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_fields'][] = 'mold_project.status';

                return $doc;
            });
        }, 'agents[0].write_fields[1]');
    }

    public function test_dashboard_and_poka_yoke_errors(): void
    {
        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['code'] = 'DASH1';

                return $doc;
            });
        }, 'dashboards[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][] = $doc['dashboards'][0];

                return $doc;
            });
        }, 'dashboards[1].code');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['roles'] = ['R9'];

                return $doc;
            });
        }, 'dashboards[0].roles[0]');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][0]['query']['sql'] = 'select * from core.sys_user';

                return $doc;
            });
        }, 'dashboards[0].widgets[0].query.sql');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][0]['query']['filter'] = '1=1; drop table core.sys_user';

                return $doc;
            });
        }, 'dashboards[0].widgets[0].query.filter');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][0]['query']['entity'] = 'ghost_entity';

                return $doc;
            });
        }, 'dashboards[0].widgets[0].query.entity');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][0]['query']['count'] = 'ghost_field';

                return $doc;
            });
        }, 'dashboards[0].widgets[0].query.count[0]');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][1]['query']['group_by'] = ['ghost_field'];

                return $doc;
            });
        }, 'dashboards[0].widgets[1].query.group_by[0]');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][1]['query']['limit'] = 0;

                return $doc;
            });
        }, 'dashboards[0].widgets[1].query.limit');

        $this->assertInvalidCode('PK-016', function (string $dir): void {
            $this->updateYaml($dir, 'dashboards.yaml', function (array $doc): array {
                $doc['dashboards'][0]['widgets'][1]['query']['order_by'] = 'status; drop table x';

                return $doc;
            });
        }, 'dashboards[0].widgets[1].query.order_by');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['message'] = 'TODO';

                return $doc;
            });
        }, 'poka_yoke[0].message');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                unset($doc['poka_yoke'][0]['message']);

                return $doc;
            });
        }, 'poka_yoke[0].message');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['scope'] = 'ghost_entity';

                return $doc;
            });
        }, 'poka_yoke[0].scope');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['scope'] = 'form:F9';

                return $doc;
            });
        }, 'poka_yoke[0].scope');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['scope'] = 'automation:A9';

                return $doc;
            });
        }, 'poka_yoke[0].scope');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][1]['implemented'] = 'builtin:not_a_real_validation';

                return $doc;
            });
        }, 'poka_yoke[1].implemented');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['guard'] = 'sleep(5)';

                return $doc;
            });
        }, 'poka_yoke[0].guard');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                unset($doc['poka_yoke'][2]['guard']);

                return $doc;
            });
        }, 'poka_yoke[2]');

        $this->assertInvalidCode('PK-001', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['code'] = 'P1';

                return $doc;
            });
        }, 'poka_yoke[0].code');

        $this->assertInvalidCode('PK-002', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][] = $doc['poka_yoke'][0];

                return $doc;
            });
        }, 'poka_yoke[3].code');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['form'] = 'F9';

                return $doc;
            });
        }, 'poka_yoke[0].form');

        $this->assertInvalidCode('PK-018', function (string $dir): void {
            $this->updateYaml($dir, 'poka_yoke.yaml', function (array $doc): array {
                $doc['poka_yoke'][0]['automation'] = 'A9';

                return $doc;
            });
        }, 'poka_yoke[0].automation');
    }

    public function test_migration_step_whitelist_and_shape_errors(): void
    {
        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][] = ['type' => 'raw_sql', 'sql' => 'alter table x'];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[5].type');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][0]['sql'] = 'alter table mold_project add column x int';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[0].sql');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][0]['field']['key'] = 'mold_no';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[0].field.key');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][0]['field']['key'] = 'tenant_id';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[0].field.key');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][0]['field']['type'] = 'sql_blob';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[0].field.type');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][0]['entity'] = 'ghost_entity';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[0].entity');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][1]['columns'] = ['ghost_column'];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[1].columns[0]');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][2]['nullable'] = 'yes';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[2].nullable');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][3]['dict_code'] = 'OTHER.project_status';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[3].dict_code');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][4]['source'] = 'sql:select 1; drop table x';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[4].source');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['version'] = '1.1';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].version');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'] = [];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            file_put_contents($dir.'/migrations/evil.php', "<?php echo 'pwn';\n");
        }, 'migrations/evil.php');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            file_put_contents($dir.'/migrations/evil.sql', "drop table core.sys_user;\n");
        }, 'migrations/evil.sql');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            mkdir($dir.'/migrations/nested');
        }, 'migrations/nested');

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $outside = tempnam(sys_get_temp_dir(), 'ai-pack-migration-');
            $this->assertIsString($outside);
            file_put_contents($outside, "[]\n");
            $this->tempFiles[] = $outside;
            symlink($outside, $dir.'/migrations/linked.yaml');
        }, 'migrations/linked.yaml');
    }

    public function test_count_limits_produce_pk_020(): void
    {
        config(['pack.limits' => [
            'tables' => 0,
            'forms' => 0,
            'automations' => 0,
            'agents' => 0,
            'dashboards' => 0,
        ]]);

        $result = $this->validate($this->fixturePath());
        $this->assertFalse($result->isValid());
        $this->assertContains('PK-020', $result->errorCodes());

        $paths = array_map(static fn ($error): string => $error->path, $result->errors);
        foreach (['counts.tables', 'counts.forms', 'counts.automations', 'counts.agents', 'counts.dashboards'] as $path) {
            $this->assertContains($path, $paths);
        }
    }

    public function test_validate_cli_human_and_json_output_and_pack_id_resolution(): void
    {
        $exit = Artisan::call('pack:validate', ['path' => $this->fixturePath()]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('Pack: MOLD 模具行业包 v1.0.0', $output);
        $this->assertStringContainsString('Checksum: ', $output);
        $this->assertStringContainsString('tables=1', $output);

        $exit = Artisan::call('pack:validate', ['path' => $this->fixturePath(), '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $exit);
        $this->assertTrue($payload['valid']);
        $this->assertSame('MOLD', $payload['pack_id']);
        $this->assertSame('1.0.0', $payload['version']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payload['manifest_checksum']);
        $this->assertSame([], $payload['errors']);
        $this->assertSame([], $payload['warnings']);

        config(['pack.packs_path' => base_path('tests/Fixtures/packs')]);
        $exit = Artisan::call('pack:validate', ['path' => 'MOLD', '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $exit);
        $this->assertTrue($payload['valid']);
        $this->assertSame('MOLD', $payload['pack_id']);

        $exit = Artisan::call('pack:validate', ['path' => 'NOPE', '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertFalse($payload['valid']);
        $this->assertSame('PK-FILE-001', $payload['errors'][0]['code']);

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['pack_id'] = 'bad';
            $manifest['version'] = '1.0';

            return $manifest;
        });

        $exit = Artisan::call('pack:validate', ['path' => $dir]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[PK-001] manifest.pack_id:', $output);
        $this->assertStringContainsString('[PK-003] manifest.version:', $output);
        $this->assertStringContainsString('error(s)', $output);

        $exit = Artisan::call('pack:validate', ['path' => $dir, '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertFalse($payload['valid']);
        $codes = array_column($payload['errors'], 'code');
        $this->assertContains('PK-001', $codes);
        $this->assertContains('PK-003', $codes);
    }

    public function test_guard_expression_validator_accepts_declarative_forms_and_rejects_sql(): void
    {
        $guards = ['all_children_completed', 'not_frozen'];

        $this->assertNull(GuardExpressionValidator::validate('not_frozen', $guards));
        $this->assertNull(GuardExpressionValidator::validate("status == 'in_progress'", $guards));
        $this->assertNull(GuardExpressionValidator::validate('amount >= 0 and plan_finish >= plan_start', $guards));
        $this->assertNull(GuardExpressionValidator::validate('due_date != null', $guards));
        $this->assertNull(GuardExpressionValidator::validate('main_object.mold_no != null', $guards));
        $this->assertNull(GuardExpressionValidator::validate("status in ('designing','in_progress')", $guards));
        $this->assertNull(GuardExpressionValidator::validate("status not in ( \"cancelled\" , 'paused' )", $guards));
        $this->assertNull(GuardExpressionValidator::validate("status in ('designing') and amount >= 0", $guards));

        $this->assertNotNull(GuardExpressionValidator::validate('', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('unknown_guard', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('sleep(1)', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('1; DROP TABLE x', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('select * from core.sys_user', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('!(amount > 0)', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('status in ()', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate("status in ('designing',)", $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('status in (select id from x)', $guards));
        $this->assertNotNull(GuardExpressionValidator::validate("status in ('a', status)", $guards));
        $this->assertNotNull(GuardExpressionValidator::validate("status in ('a'); drop table x", $guards));
        $this->assertNotNull(GuardExpressionValidator::validate('status == "a" and (amount > 0', $guards));
    }

    public function test_enum_in_guard_is_accepted_by_pack_validation(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
            $doc['transitions'][0]['guard'] = "status in ('designing','in_progress')";

            return $doc;
        });

        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));
    }

    public function test_reference_targets_are_strictly_validated_in_entities_and_migrations(): void
    {
        foreach (['sys_user; DROP TABLE x', 'sys_', 'SYS_USER', 'sys_user-1', 'core_user;drop'] as $badRef) {
            $this->assertInvalidCode('PK-006', function (string $dir) use ($badRef): void {
                $this->updateYaml($dir, 'entities.yaml', function (array $doc) use ($badRef): array {
                    $doc['entities'][0]['fields'][4]['ref'] = $badRef;

                    return $doc;
                });
            }, 'entities[0].fields[4].ref');
        }

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
            $doc['entities'][0]['fields'][] = [
                'key' => 'org_ref',
                'type' => 'reference',
                'ref' => 'core_org',
            ];

            return $doc;
        });
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));

        foreach (['sys_user;DROP', 'sys_', 'ghost_entity'] as $badRef) {
            $this->assertInvalidCode('PK-019', function (string $dir) use ($badRef): void {
                $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc) use ($badRef): array {
                    $doc[0]['steps'][0]['field'] = ['key' => 'planned_ref', 'type' => 'reference', 'ref' => $badRef];

                    return $doc;
                });
            }, 'migrations/1.1.0.yaml[0].steps[0].field.ref');
        }

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
            $doc[0]['steps'][] = [
                'type' => 'add_column',
                'entity' => 'mold_project',
                'field' => ['key' => 'owner_ref', 'type' => 'reference', 'ref' => 'sys_user'],
            ];
            $doc[0]['steps'][] = [
                'type' => 'add_column',
                'entity' => 'mold_project',
                'field' => ['key' => 'parent_ref2', 'type' => 'reference', 'ref' => 'mold_project'],
            ];

            return $doc;
        });
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));
    }

    public function test_agent_asset_and_manifest_symlink_escapes_are_errors(): void
    {
        foreach (['prompt' => 'agents/g1_prompt.md', 'output_schema' => 'agents/g1_output_schema.json'] as $assetKey => $relative) {
            $this->assertInvalidCode('PK-PATH-001', function (string $dir) use ($relative): void {
                $outside = tempnam(sys_get_temp_dir(), 'ai-pack-asset-');
                $this->assertIsString($outside);
                file_put_contents($outside, "outside\n");
                $this->tempFiles[] = $outside;
                unlink($dir.'/'.$relative);
                symlink($outside, $dir.'/'.$relative);
            }, "agents[0].{$assetKey}");
        }

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            unlink($dir.'/agents/g1_prompt.md');
            symlink(sys_get_temp_dir().'/ai-pack-missing-'.bin2hex(random_bytes(4)), $dir.'/agents/g1_prompt.md');
        }, 'agents[0].prompt');

        $this->assertInvalidCode('PK-PATH-001', function (string $dir): void {
            $outside = tempnam(sys_get_temp_dir(), 'ai-pack-manifest-');
            $this->assertIsString($outside);
            file_put_contents($outside, (string) file_get_contents($dir.'/manifest.yaml'));
            $this->tempFiles[] = $outside;
            unlink($dir.'/manifest.yaml');
            symlink($outside, $dir.'/manifest.yaml');
        }, 'manifest.yaml');
    }

    public function test_agent_cannot_write_state_machine_status_field_even_with_custom_name(): void
    {
        $dir = $this->copyPack();
        $this->switchStateMachineStatusFieldToPhase($dir);
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->switchStateMachineStatusFieldToPhase($dir);
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_fields'][] = 'mold_project.phase';

                return $doc;
            });
        }, 'agents[0].write_fields[1]');

        $this->assertInvalidCode('PK-017', function (string $dir): void {
            $this->switchStateMachineStatusFieldToPhase($dir);
            $this->updateYaml($dir, 'agents.yaml', function (array $doc): array {
                $doc['agents'][0]['write_tools'][] = 'update_phase';

                return $doc;
            });
        }, 'agents[0].write_tools[2]');
    }

    public function test_data_map_rejects_unsafe_sql_and_validates_references(): void
    {
        $badSources = [
            'sql:drop table mold_project',
            'sql:delete from mold_project',
            "sql:update mold_project set status = 'x'",
            'sql:select id from mold_project; drop table mold_project',
            'sql:select secret from mold_project',
            'sql:select id from ghost_table',
            'sql:select id, from mold_project',
            'sql:select id from mold_project where 1=1 --',
            "sql:select id from mold_project where status == 'x' or sleep(1)",
        ];

        foreach ($badSources as $badSource) {
            $this->assertInvalidCode('PK-019', function (string $dir) use ($badSource): void {
                $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc) use ($badSource): array {
                    $doc[0]['steps'][4]['source'] = $badSource;

                    return $doc;
                });
            }, 'migrations/1.1.0.yaml[0].steps[4].source');
        }

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][4]['source'] = ['entity' => 'mold_project', 'columns' => ['secret']];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[4].source.columns[0]');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][4]['source'] = ['entity' => 'mold_project', 'columns' => ['id'], 'extra' => 'x'];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[4].source');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][4]['target'] = ['entity' => 'ghost_entity', 'field' => 'status'];

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[4].target.entity');

        $this->assertInvalidCode('PK-019', function (string $dir): void {
            $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
                $doc[0]['steps'][4]['target'] = 'mold_project.ghost_field';

                return $doc;
            });
        }, 'migrations/1.1.0.yaml[0].steps[4].target.field');

        $dir = $this->copyPack();
        $this->updateYaml($dir, 'migrations/1.1.0.yaml', function (array $doc): array {
            $doc[0]['steps'][4]['source'] = [
                'entity' => 'mold_project',
                'columns' => ['id', 'status'],
                'where' => "status in ('designing','in_progress')",
            ];
            $doc[0]['steps'][4]['target'] = 'mold_project.status';

            return $doc;
        });
        $result = $this->validate($dir);
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));
    }

    public function test_cli_output_preserves_formatter_tags_in_pack_values(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['name'] = '<info>MOLD</info> Pack';

            return $manifest;
        });

        $exit = Artisan::call('pack:validate', ['path' => $dir, '--json' => true]);
        $output = Artisan::output();
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $exit);
        $this->assertTrue($payload['valid']);
        $this->assertSame('<info>MOLD</info> Pack', $payload['name']);
        $this->assertStringContainsString('<info>MOLD</info> Pack', $output);

        $exit = Artisan::call('pack:validate', ['path' => $dir]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('<info>MOLD</info> Pack', $output);

        $this->updateYaml($dir, 'manifest.yaml', function (array $manifest): array {
            $manifest['<info>bad</info>'] = true;

            return $manifest;
        });

        $exit = Artisan::call('pack:validate', ['path' => $dir]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('manifest.<info>bad</info>', $output);

        $exit = Artisan::call('pack:validate', ['path' => $dir, '--json' => true]);
        $output = Artisan::output();
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertFalse($payload['valid']);
        $this->assertStringContainsString('<info>bad</info>', $output);
    }

    private function switchStateMachineStatusFieldToPhase(string $dir): void
    {
        $this->updateYaml($dir, 'entities.yaml', function (array $doc): array {
            $doc['entities'][0]['fields'][] = [
                'key' => 'phase',
                'type' => 'enum',
                'dictionary' => 'MOLD.project_status',
                'ai' => true,
            ];

            return $doc;
        });
        $this->updateYaml($dir, 'states.yaml', function (array $doc): array {
            $doc['status_field'] = 'phase';

            return $doc;
        });
    }

    private function validate(string $path): ValidationResult
    {
        return $this->app->make(PackManifestValidator::class)->validate($path);
    }

    private function fixturePath(): string
    {
        return base_path('tests/Fixtures/packs/mold');
    }

    private function assertInvalidCode(string $code, callable $mutate, ?string $pathContains = null): ValidationResult
    {
        $dir = $this->copyPack();
        $mutate($dir);
        $result = $this->validate($dir);
        $dump = json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE);

        $this->assertFalse($result->isValid(), "Expected invalid pack for {$code}; errors: {$dump}");
        $this->assertContains($code, $result->errorCodes(), "Missing {$code}; errors: {$dump}");

        if ($pathContains !== null) {
            $matched = array_filter(
                $result->errors,
                static fn ($error): bool => str_contains($error->path, $pathContains),
            );
            $this->assertNotEmpty($matched, "No error path containing [{$pathContains}] for {$code}; errors: {$dump}");
        }

        return $result;
    }

    private function copyPack(): string
    {
        $source = $this->fixturePath();
        $target = sys_get_temp_dir().'/ai-pack-'.bin2hex(random_bytes(6));
        $this->tempDirs[] = $target;
        mkdir($target, 0777, true);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $dest = $target.'/'.$relative;

            if ($item->isDir()) {
                mkdir($dest, 0777, true);
            } else {
                copy($item->getPathname(), $dest);
            }
        }

        return $target;
    }

    private function updateYaml(string $dir, string $file, callable $mutate): void
    {
        $path = $dir.'/'.$file;
        $doc = Yaml::parseFile($path);
        $doc = $mutate($doc);
        file_put_contents($path, Yaml::dump($doc, 8, 2));
    }

    private function removeDirectory(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }

        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
