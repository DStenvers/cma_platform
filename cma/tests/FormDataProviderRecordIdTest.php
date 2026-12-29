<?php
/**
 * [ID] in the SQL of a combobox field is the record on screen. The options filled it in, but looking up the label of the saved value
 * did not: Access then reported "The specified field '[id]' could refer to more than one table" and the field had no label (Rooster,
 * evaluation document).
 *
 * Run with: php tests/TestRunner.php FormDataProviderRecordIdTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';

use Cma\FormDataProvider;

class FormDataProviderRecordIdTest extends TestCase
{
    private function vul(string $sql, string $id): string
    {
        return (new \ReflectionClass(FormDataProvider::class))->getMethod('fillRecordId')->invoke(null, $sql, $id);
    }

    public function testExistingRecord(): void
    {
        $this->assertSame('WHERE tblAgenda.ID=628 AND x=628', $this->vul('WHERE tblAgenda.ID=[id] AND x=[ProdID]', '628'));
    }

    public function testNewRecordStillRuns(): void
    {
        foreach (['', 'new'] as $id) {
            $this->assertSame('WHERE a.ID IS NULL AND b<>-1', $this->vul('WHERE a.ID= [ID] AND b<>[recordId]', $id));
        }
    }

    public function testLabelLookupFillsTheRecord(): void
    {
        $conn = new \PDO('sqlite::memory:');
        $conn->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $conn->exec('CREATE TABLE a (ID INTEGER, fkB INTEGER)');
        $conn->exec('CREATE TABLE b (ID INTEGER, Naam TEXT)');
        $conn->exec("INSERT INTO a VALUES (628, 4)");
        $conn->exec("INSERT INTO b VALUES (4, 'Evaluatie')");
        $form = ['fields' => [['name' => 'fkB', 'type' => 'combobox', 'sourceTable' => 'b', 'idField' => 'ID', 'displayField' => 'Naam',
            'sql' => 'SELECT b.ID, b.Naam FROM b INNER JOIN a ON a.fkB = b.ID WHERE a.ID = [id]']]];
        $labels = (new \ReflectionClass(FormDataProvider::class))->getMethod('resolveJsonFormFkLabels')->invoke(null, $form, ['fkB' => 4], $conn, '628');
        $this->assertSame(['fkB__label' => 'Evaluatie'], $labels);
    }
}
