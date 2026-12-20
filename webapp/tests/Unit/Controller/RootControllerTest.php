<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Tests\Unit\BaseTestCase;

class RootControllerTest extends BaseTestCase
{
    protected array $roles = ['team'];

    public function testMarkdownPreviewEnforcesMaxBodyLength(): void
    {
        $this->withChangedConfiguration('clar_max_body_length', 10, function (): void {
            $withinLimit = str_repeat('é', 10);
            $this->client->request('POST', '/markdown-preview', ['message' => $withinLimit]);
            self::assertResponseStatusCodeSame(200);
            $data = json_decode((string)$this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString($withinLimit, $data['html']);

            $this->client->request('POST', '/markdown-preview', ['message' => str_repeat('a', 11)]);
            self::assertResponseStatusCodeSame(400);
        });

        $this->withChangedConfiguration('clar_max_body_length', 0, function (): void {
            $this->client->request('POST', '/markdown-preview', ['message' => str_repeat('a', 11)]);
            self::assertResponseStatusCodeSame(200);
        });
    }
}
