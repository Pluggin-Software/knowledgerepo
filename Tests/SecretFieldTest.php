<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries\Core;
use estuaries\Secrets;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;

/**
 * The Secret Field (3.4.0): plain text on the form and the page, ciphertext in
 * the database.
 */
final class SecretFieldTest extends TestCase
{
    private string $config_root;

    protected function setUp(): void
    {
        Secrets::reset();
        $this->config_root = sys_get_temp_dir() . '/krepo_secret_' . bin2hex(random_bytes(4));
        mkdir($this->config_root . '/config', 0700, true);
    }

    protected function tearDown(): void
    {
        Secrets::reset();
        @unlink($this->config_root . '/config/' . Secrets::KEY_FILE);
        @rmdir($this->config_root . '/config');
        @rmdir($this->config_root);
    }

    private function key(): string
    {
        return random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /** A repo on a database that has (or has not) had 3.4.0. */
    private function repo(bool $migrated = true): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $db = new FakeDB();
        $db->willReturn('select', ['c' => $migrated ? 1 : 0]);
        $repo->db = $db;

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config_root = $this->config_root;
        $repo->core = $core;

        return $repo;
    }

    /** @return array{0: bool, 1: ?string} */
    private function toWrite(KnowledgeRepo $repo, string $posted, array $existing = []): array
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'secret_to_write'))
            ->invoke($repo, $posted, $existing);
    }

    public function testWhatIsStoredIsNotThePlaintext(): void
    {
        $sealed = KnowledgeRepo::seal_secret('hunter2', $this->key());

        self::assertNotNull($sealed);
        self::assertStringNotContainsString('hunter2', $sealed);
        self::assertTrue(Secrets::is_encrypted($sealed));
    }

    public function testItOpensWithTheSameKey(): void
    {
        $key = $this->key();

        self::assertSame(
            ['value' => 'hunter2', 'stored' => true, 'readable' => true],
            KnowledgeRepo::open_secret(KnowledgeRepo::seal_secret('hunter2', $key), $key)
        );
    }

    public function testAnEmptyBoxStoresNullNotAnEncryptedBlank(): void
    {
        self::assertNull(KnowledgeRepo::seal_secret("  \n", $this->key()));
    }

    /** A dump restored on another server: stored, but NOT "no secret". */
    public function testAnotherServersKeyReadsAsUnreadableNotEmpty(): void
    {
        $sealed = KnowledgeRepo::seal_secret('hunter2', $this->key());

        self::assertSame(
            ['value' => '', 'stored' => true, 'readable' => false],
            KnowledgeRepo::open_secret($sealed, $this->key())
        );
    }

    public function testNothingStoredIsReadable(): void
    {
        self::assertSame(
            ['value' => '', 'stored' => false, 'readable' => true],
            KnowledgeRepo::open_secret(null, null)
        );
    }

    public function testANewSecretIsWrittenEncrypted(): void
    {
        [$write, $value] = $this->toWrite($this->repo(), 'hunter2');

        self::assertTrue($write);
        self::assertStringNotContainsString('hunter2', (string) $value);
        self::assertSame(
            'hunter2',
            KnowledgeRepo::open_secret($value, Secrets::key($this->config_root))['value']
        );
    }

    /** Re-encrypting would change the bytes and stamp date_modified. */
    public function testAnUnchangedSecretIsLeftAlone(): void
    {
        $existing = ['secret' => ['value' => 'hunter2', 'stored' => true, 'readable' => true]];

        self::assertSame([false, null], $this->toWrite($this->repo(), 'hunter2', $existing));
    }

    public function testEmptyingTheBoxClearsAReadableSecret(): void
    {
        $existing = ['secret' => ['value' => 'hunter2', 'stored' => true, 'readable' => true]];

        self::assertSame([true, null], $this->toWrite($this->repo(), '', $existing));
    }

    /** The form showed an empty box because it could not decrypt; saving must not erase. */
    public function testAnEmptyBoxNeverErasesASecretThisServerCannotRead(): void
    {
        $existing = ['secret' => ['value' => '', 'stored' => true, 'readable' => false]];

        self::assertSame([false, null], $this->toWrite($this->repo(), '', $existing));
    }

    public function testAnUnmigratedDatabaseNeverNamesTheColumn(): void
    {
        self::assertSame([false, null], $this->toWrite($this->repo(false), 'hunter2'));
    }
}
