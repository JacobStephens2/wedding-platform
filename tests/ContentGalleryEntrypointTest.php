<?php

declare(strict_types=1);

namespace Wedding\Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wedding\Tests\support\ContentGalleryHttp;
use Wedding\Tests\support\LocalMariaDb;

final class ContentGalleryEntrypointTest extends TestCase
{
    private static LocalMariaDb $database;
    private ContentGalleryHttp $http;

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
        try {
            $sql = dirname(__DIR__) . '/private/sql/';
            foreach (['create_content_tables', 'create_gallery_photos_table', 'add_story_section_to_gallery'] as $migration) {
                self::$database->pdo->exec((string) file_get_contents($sql . $migration . '.sql'));
            }
        } catch (\Throwable $error) {
            self::$database->close();
            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$database)) {
            self::$database->close();
        }
    }

    protected function setUp(): void
    {
        self::$database->pdo->exec(<<<'SQL'
            TRUNCATE TABLE site_content;
            TRUNCATE TABLE content_blocks;
            TRUNCATE TABLE gallery_photos;
            INSERT INTO site_content (setting_key, setting_value) VALUES ('couple_names', 'Sample Couple');
            INSERT INTO content_blocks (page, section_key, heading, body, published)
                VALUES ('story', 'sample_section', 'First meeting', 'We met in the park.', 0);
            INSERT INTO gallery_photos (path, alt, photo_date)
                VALUES ('gallery/sample.png', 'Sample landscape', '2026-03-21');
            SQL);
        $this->http = new ContentGalleryHttp(self::$database);
    }

    protected function tearDown(): void
    {
        if (isset($this->http)) {
            $this->http->close();
        }
    }

    public function testUnverifiedScalarSaveLeavesContentUnchanged(): void
    {
        $response = $this->http->post('/admin-content', http_build_query([
            'action' => 'save_scalars',
            'couple_names' => 'Changed',
        ]));
        $values = $this->column("SELECT setting_value FROM site_content WHERE setting_key = 'couple_names'");

        self::assertSame([403, ['Sample Couple']], [$response['status'], $values]);
        self::assertStringContainsString('Invalid CSRF token', $response['body']);
    }

    public function testLegacyGalleryDeleteGetLeavesPhotoUnchanged(): void
    {
        $response = $this->http->get('/admin-gallery?delete=1');
        $photos = $this->column('SELECT alt FROM gallery_photos');

        self::assertSame([200, ['Sample landscape']], [$response['status'], $photos]);
    }

    public function testLegacyContentDeleteGetLeavesSectionUnchanged(): void
    {
        $response = $this->http->get('/admin-content?delete_block=1');

        self::assertSame(200, $response['status']);
        self::assertStringContainsString('sample_section', $response['body']);
        self::assertSame(['sample_section'], $this->column('SELECT section_key FROM content_blocks'));
    }

    /** @return array<string, array{string, array<string,string>, string, list<string|int>, int, string, bool}> */
    public static function mutations(): array
    {
        $newPhoto = ['add_photo' => '1', 'path' => 'gallery/new.png', 'photo_date' => '2026-03-22', 'alt' => 'New photo'];
        $editedPhoto = ['update_photo' => '1', 'photo_id' => '1', 'path' => 'gallery/sample.png',
            'photo_date' => '2026-03-21', 'alt' => 'Edited photo'];
        return [
            'save site details' => ['/admin-content', ['action' => 'save_scalars', 'couple_names' => 'Alex and Jordan'],
                'SELECT setting_value FROM site_content', ['Alex and Jordan'], 200, 'Saved 1 site detail fields.', false],
            'add section' => ['/admin-content', ['action' => 'save_block', 'page' => 'about', 'section_key' => 'schedule', 'heading' => 'Schedule'],
                'SELECT section_key FROM content_blocks ORDER BY id', ['sample_section', 'schedule'], 200, 'Section added.', false],
            'edit section' => ['/admin-content', ['action' => 'save_block', 'block_id' => '1', 'heading' => 'A new heading'],
                'SELECT heading FROM content_blocks', ['A new heading'], 200, 'Section updated.', false],
            'publish section' => ['/admin-content', ['action' => 'save_block', 'block_id' => '1', 'heading' => 'First meeting',
                'body' => 'We met in the park.', 'published' => 'on'],
                'SELECT published FROM content_blocks', [1], 200, 'Section updated.', false],
            'delete section' => ['/admin-content', ['action' => 'delete_block', 'block_id' => '1'],
                'SELECT id FROM content_blocks', [], 200, 'Section deleted.', false],
            'add gallery path' => ['/admin-gallery', $newPhoto,
                'SELECT path FROM gallery_photos ORDER BY id', ['gallery/sample.png', 'gallery/new.png'], 302, 'Location: /admin-gallery?added=1', false],
            'edit gallery photo' => ['/admin-gallery?edit=1', $editedPhoto,
                'SELECT alt FROM gallery_photos', ['Edited photo'], 302, 'Location: /admin-gallery?updated=1', false],
            'upload new photo' => ['/admin-gallery', array_replace($newPhoto, ['path' => '']),
                'SELECT alt FROM gallery_photos ORDER BY id', ['Sample landscape', 'New photo'], 302, 'Location: /admin-gallery?added=1', true],
            'upload replacement photo' => ['/admin-gallery?edit=1', array_replace($editedPhoto, ['path' => '']),
                'SELECT alt FROM gallery_photos', ['Edited photo'], 302, 'Location: /admin-gallery?updated=1', true],
            'delete gallery photo' => ['/admin-gallery', ['delete_photo' => '1'],
                'SELECT id FROM gallery_photos', [], 302, 'Location: /admin-gallery?deleted=1', false],
        ];
    }

    /**
     * @param array<string,string> $fields
     * @param list<string|int> $expected
     */
    #[DataProvider('mutations')]
    public function testMutationRequiresVerificationAndPersistsWhenVerified(
        string $page,
        array $fields,
        string $query,
        array $expected,
        int $successStatus,
        string $successMessage,
        bool $upload,
    ): void {
        [$path, $hiddenFields] = $this->mutationForm($page, $fields, $upload);
        $submission = $hiddenFields + $fields;

        $before = $this->databaseContents();
        $invalidToken = $this->submit($path, array_replace($submission, ['csrf_token' => 'invalid']), $upload);
        self::assertSame(403, $invalidToken['status']);
        self::assertStringContainsString('Invalid CSRF token', $invalidToken['body']);
        self::assertSame($before, $this->databaseContents());
        self::assertSame([], $this->http->uploadedPhotos());

        $missingOrigin = $this->submit($path, $submission, $upload, sameOrigin: false);
        self::assertSame(403, $missingOrigin['status']);
        self::assertStringContainsString('Invalid request origin', $missingOrigin['body']);
        self::assertSame($before, $this->databaseContents());
        self::assertSame([], $this->http->uploadedPhotos());

        $verified = $this->submit($path, $submission, $upload);
        self::assertSame($successStatus, $verified['status']);
        self::assertStringContainsString($successMessage, $successStatus === 302 ? $verified['headers'] : $verified['body']);
        self::assertSame($expected, $this->column($query));
        if ($upload) {
            $files = $this->http->uploadedPhotos();
            self::assertCount(1, $files);
            self::assertContains('gallery/' . $files[0], $this->column('SELECT path FROM gallery_photos'));
        }
    }

    /**
     * @param array<string,string> $fields
     * @return array{string, array<string,string>}
     */
    private function mutationForm(string $page, array $fields, bool $upload): array
    {
        $response = $this->http->get($page);
        self::assertSame(200, $response['status']);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($response['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $selector = '//form';
        foreach (['action', 'block_id', 'page', 'add_photo', 'update_photo', 'photo_id', 'delete_photo'] as $name) {
            if (isset($fields[$name])) {
                $selector .= sprintf('[.//input[@type="hidden" and @name="%s" and @value="%s"]]', $name, $fields[$name]);
            }
        }
        $forms = $xpath->query($selector);
        self::assertNotFalse($forms);
        self::assertCount(1, $forms);
        $form = $forms->item(0);
        self::assertInstanceOf(DOMElement::class, $form);
        self::assertSame('POST', strtoupper($form->getAttribute('method')));
        $path = $form->getAttribute('action');
        self::assertSame(explode('?', $page, 2)[0], $path);

        if (($fields['action'] ?? '') === 'delete_block') {
            self::assertStringContainsString("confirm('Delete this section?')", $form->getAttribute('onsubmit'));
        }
        if (isset($fields['delete_photo'])) {
            self::assertStringContainsString("confirm('Remove this photo from the gallery?')", $form->getAttribute('onsubmit'));
        }
        if ($upload) {
            self::assertSame('multipart/form-data', $form->getAttribute('enctype'));
            self::assertSame(1.0, $xpath->evaluate('count(.//input[@type="file" and @name="photo_upload"])', $form));
        }

        $inputs = $xpath->query('.//input[@type="hidden" and @name]', $form);
        self::assertNotFalse($inputs);
        $hiddenFields = [];
        foreach ($inputs as $input) {
            self::assertInstanceOf(DOMElement::class, $input);
            $hiddenFields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertNotSame('', $hiddenFields['csrf_token'] ?? '', 'The rendered form needs a session token.');
        foreach (array_keys(array_diff_key($fields, $hiddenFields)) as $name) {
            $type = $name === 'published' ? ' and @type="checkbox"' : '';
            $control = sprintf('.//*[self::input or self::select or self::textarea][@name="%s" and not(@disabled)%s]', $name, $type);
            self::assertSame(1.0, $xpath->evaluate('count(' . $control . ')', $form), "Expected an editable $name control.");
        }
        return [$path, $hiddenFields];
    }

    /** @return list<array<mixed>> */
    private function databaseContents(): array
    {
        $contents = [];
        foreach (['SELECT * FROM site_content ORDER BY setting_key', 'SELECT * FROM content_blocks ORDER BY id',
            'SELECT * FROM gallery_photos ORDER BY id'] as $query) {
            $statement = self::$database->pdo->query($query);
            self::assertNotFalse($statement);
            $contents[] = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        return $contents;
    }

    /**
     * @param array<string,string> $fields
     * @return array{status:int,body:string,headers:string}
     */
    private function submit(string $path, array $fields, bool $upload, bool $sameOrigin = true): array
    {
        if (!$upload) {
            return $this->http->post($path, http_build_query($fields), sameOrigin: $sameOrigin);
        }

        $boundary = 'content-gallery-test-form';
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        $photo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZkAAAAASUVORK5CYII=');
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"photo_upload\"; filename=\"example.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n$photo\r\n--$boundary--\r\n";
        return $this->http->post($path, $body, 'multipart/form-data; boundary=' . $boundary, $sameOrigin);
    }

    /** @return array<mixed> */
    private function column(string $query): array
    {
        $statement = self::$database->pdo->query($query);
        self::assertNotFalse($statement);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }
}
