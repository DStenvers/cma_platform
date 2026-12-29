<?php
/**
 * Folder.Files en Folder.SubFolders zonder haakjes, zoals VBScript ze schrijft: For Each f In fso.GetFolder(p).Files.
 *
 * Run with: php tests/TestRunner.php FsoFolderFilesTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__, 2) . '/src/library/FileSystemObject.php';

use App\Library\FileSystemObject;

class FsoFolderFilesTest extends TestCase
{
    private string $map = '';

    public function setUp(): void
    {
        $this->map = sys_get_temp_dir() . '/fso_' . bin2hex(random_bytes(4));
        mkdir($this->map . '/sub', 0777, true);
        file_put_contents($this->map . '/a.tmp', 'x');
    }

    public function tearDown(): void
    {
        @unlink($this->map . '/a.tmp'); @rmdir($this->map . '/sub'); @rmdir($this->map);
    }

    public function testBestandenEnMappenAlsEigenschap(): void
    {
        $f = (new FileSystemObject())->GetFolder($this->map);
        foreach (['files', 'Files'] as $naam) { $this->assertEquals(['a.tmp'], array_map(static fn($x) => $x->name, $f->$naam)); }
        $this->assertEquals(['sub'], array_map(static fn($x) => $x->name, $f->subfolders));
        $this->assertEquals(count($f->Files()), count($f->files));
    }
}
