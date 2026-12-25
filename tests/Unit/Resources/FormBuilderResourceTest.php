<?php

namespace ESolution\DataSources\Tests\Unit\Resources;

use ESolution\DataSources\Models\FormBuilder;
use ESolution\DataSources\Resources\FormBuilderResource;
use ESolution\DataSources\Tests\TestCase;

class FormBuilderResourceTest extends TestCase
{
    public function test_it_transforms_list_detail_and_schema_payloads(): void
    {
        $formBuilder = (new FormBuilder())->forceFill([
            'id' => 1,
            'code' => 'CUSTOMER_FORM',
            'name' => 'Customer Form',
            'enabled' => true,
            'schema' => [
                'title' => 'Customer Form',
                'layout' => ['columns' => 2],
                'fields' => [],
            ],
        ]);

        // List and detail endpoints share the full model payload (summary() was removed in d744dc9).
        $detail = [
            'id' => 1,
            'code' => 'CUSTOMER_FORM',
            'name' => 'Customer Form',
            'enabled' => true,
            'schema' => [
                'title' => 'Customer Form',
                'layout' => ['columns' => 2],
                'fields' => [],
            ],
        ];

        $this->assertSame($detail, FormBuilderResource::detail($formBuilder));
        $this->assertSame([$detail], FormBuilderResource::summaries([$formBuilder, 'not-a-model']));

        $this->assertSame([
            'title' => 'Customer Form',
            'layout' => ['columns' => 2],
            'fields' => [],
        ], FormBuilderResource::schema($formBuilder));
    }

}
