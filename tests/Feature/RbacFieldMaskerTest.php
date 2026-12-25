<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\FieldMasker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/RbacFixtures.php';

class RbacFieldMaskerTest extends TestCase
{
    use RbacFixtures, RefreshDatabase;

    private FieldMasker $masker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->masker = $this->app->make(FieldMasker::class);
    }

    public function test_baseline_defaults_mask_phone_email_id_card_and_hide_price(): void
    {
        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin');

        $input = [
            'id' => 1,
            'name' => 'Zhang',
            'mobile' => '13812345678',
            'contact_phone' => '021-55556666',
            'email' => 'alice@example.com',
            'id_card' => '110101199001011234',
            'price' => '100.00',
            'unit_price' => '50.00',
            'status' => 'active',
        ];
        $copy = $input;

        $masked = $this->masker->mask($user, 'mold_project', $input);

        $this->assertSame('Zhang', $masked['name']);
        $this->assertSame('138****5678', $masked['mobile']);
        $this->assertSame('021****6666', $masked['contact_phone']);
        $this->assertSame('a***@example.com', $masked['email']);
        $this->assertSame('1101**********1234', $masked['id_card']);
        $this->assertSame('active', $masked['status']);
        $this->assertArrayNotHasKey('price', $masked);
        $this->assertArrayNotHasKey('unit_price', $masked);
        $this->assertSame($copy, $input);

        $noRoleUser = $this->makeUser($tenant);
        $this->assertSame('138****5678', $this->masker->mask($noRoleUser, 'mold_project', ['mobile' => '13812345678'])['mobile']);
        $this->assertArrayNotHasKey('price', $this->masker->mask($noRoleUser, 'mold_project', ['price' => 10]));
    }

    public function test_role_field_masks_allow_hide_null_and_partial_overrides(): void
    {
        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'field_masks' => [
                    'price' => ['mask' => 'allow'],
                    'mobile' => ['mask' => 'hide'],
                    'email' => ['mask' => 'null'],
                    'secret_note' => ['mask' => 'hide'],
                    'contact_phone' => ['mask' => 'partial', 'type' => 'mobile'],
                ],
            ],
        ]);

        $input = [
            'id' => 2,
            'name' => 'Li',
            'price' => '99.00',
            'mobile' => '13812345678',
            'email' => 'li@example.com',
            'secret_note' => 'top secret',
            'contact_phone' => '13800001111',
        ];

        $masked = $this->masker->mask($user, 'mold_project', $input);

        $this->assertSame('99.00', $masked['price']);
        $this->assertSame('138****1111', $masked['contact_phone']);
        $this->assertArrayNotHasKey('mobile', $masked);
        $this->assertArrayNotHasKey('secret_note', $masked);
        $this->assertArrayHasKey('email', $masked);
        $this->assertNull($masked['email']);
        $this->assertSame('top secret', $input['secret_note']);
    }

    public function test_entity_scoped_field_masks_and_fully_hidden_sensitive_fields(): void
    {
        $tenant = $this->makeTenant();
        [$scopedUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'field_masks' => [
                    'mold_project' => [
                        'price' => ['mask' => 'allow'],
                        'mobile' => ['mask' => 'partial', 'type' => 'mobile'],
                        'email' => 'hide',
                        'id_card' => 'hide',
                        'phone' => 'hide',
                    ],
                ],
            ],
        ]);

        $input = [
            'id' => 3,
            'name' => 'Wang',
            'price' => '120',
            'mobile' => '13912345678',
            'email' => 'wang@example.com',
            'id_card' => '110101199001011234',
            'phone' => '01088889999',
        ];

        $masked = $this->masker->mask($scopedUser, 'mold_project', $input);
        $this->assertSame(['id', 'name', 'price', 'mobile'], array_keys($masked));
        $this->assertSame('120', $masked['price']);
        $this->assertSame('139****5678', $masked['mobile']);

        $otherEntity = $this->masker->mask($scopedUser, 'other_entity', $input);
        $this->assertArrayNotHasKey('price', $otherEntity);
        $this->assertSame('139****5678', $otherEntity['mobile']);
        $this->assertSame('w***@example.com', $otherEntity['email']);
        $this->assertSame('1101**********1234', $otherEntity['id_card']);

        [$deniedUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'field_masks' => [
                    'mobile' => ['mask' => 'hide'],
                    'phone' => ['mask' => 'hide'],
                    'email' => ['mask' => 'hide'],
                    'id_card' => ['mask' => 'hide'],
                    'price' => ['mask' => 'hide'],
                    'secret_note' => ['mask' => 'hide'],
                ],
            ],
        ]);
        $denied = $this->masker->mask($deniedUser, 'mold_project', [
            'id' => 4,
            'name' => 'Zhao',
            'mobile' => '13812345678',
            'phone' => '010-12345678',
            'email' => 'zhao@example.com',
            'id_card' => '110101199001011234',
            'price' => '88',
            'secret_note' => 'x',
        ]);
        $this->assertSame(['id' => 4, 'name' => 'Zhao'], $denied);
    }

    public function test_sensitivity_levels_and_manifest_field_rules(): void
    {
        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin');

        $rules = [
            ['key' => 'salary', 'sensitivity_level' => 'secret'],
            ['key' => 'cost', 'sensitivity_level' => 'confidential'],
            ['key' => 'remark', 'sensitivity_level' => 'internal'],
            ['key' => 'public_note', 'sensitivity_level' => 'public'],
            ['key' => 'note', 'sensitive' => true],
            ['key' => 'custom_mobile', 'mask' => 'partial', 'type' => 'mobile'],
            ['key' => 'mobile', 'sensitive' => true],
        ];
        $data = [
            'salary' => '10000',
            'cost' => '5000',
            'remark' => 'fine',
            'public_note' => 'open',
            'note' => 'hidden',
            'custom_mobile' => '13912345678',
            'mobile' => '13812345678',
        ];

        $masked = $this->masker->mask($user, 'employee', $data, $rules);
        $this->assertArrayNotHasKey('salary', $masked);
        $this->assertSame('5****0', $masked['cost']);
        $this->assertSame('fine', $masked['remark']);
        $this->assertSame('open', $masked['public_note']);
        $this->assertArrayNotHasKey('note', $masked);
        $this->assertSame('139****5678', $masked['custom_mobile']);
        $this->assertSame('138****5678', $masked['mobile']);

        $mapped = $this->masker->mask($user, 'employee', [
            'salary' => '9000',
            'cost' => '3000',
            'contact_email' => 'bob@example.com',
        ], [
            'salary' => ['sensitivity_level' => 'secret'],
            'cost' => 'confidential',
            'contact_email' => ['mask' => 'partial', 'type' => 'email'],
        ]);
        $this->assertArrayNotHasKey('salary', $mapped);
        $this->assertSame('3****0', $mapped['cost']);
        $this->assertSame('b***@example.com', $mapped['contact_email']);
    }

    public function test_multiple_roles_use_most_permissive_mask_and_ignore_disabled_roles(): void
    {
        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'observer', [
            'permissions' => [
                'field_masks' => [
                    'price' => ['mask' => 'hide'],
                    'mobile' => ['mask' => 'hide'],
                    'email' => ['mask' => 'hide'],
                ],
            ],
        ]);
        $this->assignRole($user, $this->makeRole($tenant, 'executive', [
            'permissions' => [
                'field_masks' => [
                    'price' => ['mask' => 'allow'],
                    'mobile' => ['mask' => 'partial', 'type' => 'mobile'],
                    'email' => ['mask' => 'partial', 'type' => 'email'],
                ],
            ],
        ]));
        $this->assignRole($user, $this->makeRole($tenant, 'domain_admin', [
            'role_code' => 'DISABLED_FIELDS',
            'enabled' => false,
            'permissions' => ['field_masks' => ['price' => ['mask' => 'hide']]],
        ]));

        $masked = $this->masker->mask($user, 'mold_project', [
            'price' => '10',
            'mobile' => '13812345678',
            'email' => 'a@example.com',
            'name' => 'N',
        ]);
        $this->assertSame('10', $masked['price']);
        $this->assertSame('138****5678', $masked['mobile']);
        $this->assertSame('a***@example.com', $masked['email']);

        [$secondUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['field_masks' => ['mobile' => ['mask' => 'hide']]],
        ]);
        $this->assignRole($secondUser, $this->makeRole($tenant, 'domain_admin', [
            'permissions' => ['archetype_defaults' => false],
        ]));
        $maskedSecond = $this->masker->mask($secondUser, 'mold_project', [
            'mobile' => '13812345678',
            'price' => '5',
        ]);
        $this->assertSame('138****5678', $maskedSecond['mobile']);
        $this->assertArrayNotHasKey('price', $maskedSecond);
    }

    public function test_lists_nested_payloads_nulls_and_depth_are_safe(): void
    {
        $tenant = $this->makeTenant();
        [$user] = $this->makeUserWithRole($tenant, 'domain_admin');

        $this->assertSame([], $this->masker->mask($user, 'mold_project', []));

        $rows = [
            [
                'id' => 1,
                'mobile' => '13812345678',
                'price' => '10',
                'nested' => [
                    'email' => 'bob@example.com',
                    'items' => [
                        ['mobile' => '13900001111', 'price' => '5', 'note' => 'ok'],
                    ],
                ],
            ],
            ['id' => 2, 'mobile' => null, 'price' => null, 'email' => null, 'name' => 'B'],
        ];

        $maskedRows = $this->masker->mask($user, 'mold_project', $rows);
        $this->assertCount(2, $maskedRows);
        $this->assertSame('138****5678', $maskedRows[0]['mobile']);
        $this->assertArrayNotHasKey('price', $maskedRows[0]);
        $this->assertSame('b***@example.com', $maskedRows[0]['nested']['email']);
        $this->assertSame('139****1111', $maskedRows[0]['nested']['items'][0]['mobile']);
        $this->assertArrayNotHasKey('price', $maskedRows[0]['nested']['items'][0]);
        $this->assertSame('ok', $maskedRows[0]['nested']['items'][0]['note']);
        $this->assertNull($maskedRows[1]['mobile']);
        $this->assertNull($maskedRows[1]['email']);
        $this->assertArrayNotHasKey('price', $maskedRows[1]);
        $this->assertSame('B', $maskedRows[1]['name']);
        $this->assertSame('13812345678', $rows[0]['mobile']);

        $deep = ['mobile' => '13812345678'];
        for ($i = 0; $i < 40; $i++) {
            $deep = ['level'.$i => $deep];
        }
        $maskedDeep = $this->masker->mask($user, 'mold_project', $deep);
        $this->assertStringNotContainsString('13812345678', (string) json_encode($maskedDeep));
    }
}
