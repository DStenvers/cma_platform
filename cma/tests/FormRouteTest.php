<?php
/**
 * Tests for Cma\FormRoute — the canonical inbound URL contract.
 *
 * Run with: php tests/TestRunner.php FormRouteTest
 */

require_once dirname(__DIR__) . '/autoload.php';
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/FormRoute.php';

use Cma\FormRoute;

class FormRouteTest extends TestCase
{
    public function setUp(): void
    {
        $_GET = [];
    }

    public function tearDown(): void
    {
        $_GET = [];
    }

    /** The bug this fixes: /cma/form/<form>/<id> arrives as formID=<id>. */
    public function testTopLevelRecordFromFormIDSlug(): void
    {
        $_GET = ['form' => 'steensoorten_producten', 'formID' => '4984'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('steensoorten_producten', $route->form);
        $this->assertEquals('4984', $route->recordId);
        $this->assertFalse($route->isNew);
        $this->assertNull($route->parentId);
    }

    public function testNewRecordFromNewSlug(): void
    {
        $_GET = ['form' => 'opleidingen', 'formID' => 'new'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('opleidingen', $route->form);
        $this->assertNull($route->recordId);
        $this->assertTrue($route->isNew);
    }

    public function testNewRecordFromNewFlag(): void
    {
        $_GET = ['form' => 'opleidingen', 'New' => 'Y'];
        $route = FormRoute::fromRequest();

        $this->assertTrue($route->isNew);
        $this->assertNull($route->recordId);
    }

    public function testExplicitIdWinsOverFormIDSlug(): void
    {
        $_GET = ['form' => 'x', 'id' => '7', 'formID' => '4984'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('7', $route->recordId);
    }

    public function testCapitalIDIsRead(): void
    {
        $_GET = ['form' => 'x', 'ID' => '12'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('12', $route->recordId);
    }

    /** ID=0 is the "add without subforms" mode — must survive as '0', not null. */
    public function testZeroRecordIdSurvives(): void
    {
        $_GET = ['form' => 'x', 'formID' => '0'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('0', $route->recordId);
        $this->assertFalse($route->isNew);
    }

    public function testAlphanumericRecordId(): void
    {
        $_GET = ['form' => 'x', 'formID' => 'C47'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('C47', $route->recordId);
    }

    public function testCopyMode(): void
    {
        $_GET = ['form' => 'x', 'id' => '5', 'copy' => 'Y'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('5', $route->recordId);
        $this->assertTrue($route->isCopy);
    }

    public function testPopupSubformRecord(): void
    {
        $_GET = [
            'form' => 'steensoorten',
            'formID' => '123',
            'popup' => 'producten',
            'popupID' => '456',
        ];
        $route = FormRoute::fromRequest();

        $this->assertEquals('producten', $route->form);
        $this->assertEquals('456', $route->recordId);
        $this->assertEquals('123', $route->parentId);
        $this->assertFalse($route->isNew);
    }

    public function testPopupSubformNew(): void
    {
        $_GET = [
            'form' => 'steensoorten',
            'formID' => '123',
            'popup' => 'producten',
            'popupID' => 'new',
        ];
        $route = FormRoute::fromRequest();

        $this->assertEquals('producten', $route->form);
        $this->assertNull($route->recordId);
        $this->assertEquals('123', $route->parentId);
        $this->assertTrue($route->isNew);
    }

    public function testExplicitParentIdOverridesPopupParent(): void
    {
        $_GET = [
            'form' => 'p',
            'formID' => '1',
            'popup' => 's',
            'popupID' => '2',
            'parentID' => '9',
            'parentField' => 'parentId',
        ];
        $route = FormRoute::fromRequest();

        $this->assertEquals('9', $route->parentId);
        $this->assertEquals('parentId', $route->parentField);
    }

    public function testViewPassthrough(): void
    {
        $_GET = ['form' => 'x', 'view' => 'table'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('table', $route->view);
    }

    public function testEmptyFormWhenNoParams(): void
    {
        $_GET = [];
        $route = FormRoute::fromRequest();

        $this->assertEquals('', $route->form);
        $this->assertNull($route->recordId);
        $this->assertFalse($route->isNew);
    }

    // ------------------------------------------------------------------
    // Additional coverage: New=Y semantics, copy, popup list mode,
    // parentIdString() accessor, defaults.
    // ------------------------------------------------------------------

    /** Docblock contract: New=Y next to an id must KEEP the id (not clear it). */
    public function testNewFlagKeepsExistingRecordId(): void
    {
        $_GET = ['form' => 'x', 'id' => '7', 'New' => 'Y'];
        $route = FormRoute::fromRequest();

        $this->assertTrue($route->isNew);
        $this->assertEquals('7', $route->recordId, 'New=Y must not clear an explicit id');
    }

    /** copy=Y on a new record: isCopy true, no record id. */
    public function testCopyFlagWithoutId(): void
    {
        $_GET = ['form' => 'x', 'copy' => 'Y'];
        $route = FormRoute::fromRequest();

        $this->assertTrue($route->isCopy);
        $this->assertNull($route->recordId);
    }

    /** copy defaults to false when the flag is absent. */
    public function testCopyDefaultsFalse(): void
    {
        $_GET = ['form' => 'x', 'id' => '5'];
        $route = FormRoute::fromRequest();

        $this->assertFalse($route->isCopy);
    }

    /** Popup with no popupID is subform LIST mode: no record, not new. */
    public function testPopupListModeWhenNoPopupId(): void
    {
        $_GET = ['form' => 'parent', 'formID' => '123', 'popup' => 'producten'];
        $route = FormRoute::fromRequest();

        $this->assertEquals('producten', $route->form);
        $this->assertNull($route->recordId);
        $this->assertFalse($route->isNew);
        $this->assertEquals('123', $route->parentId);
    }

    /** Popup with empty parent formID leaves parentId null (not ''). */
    public function testPopupParentNullWhenFormIdEmpty(): void
    {
        $_GET = ['form' => 'parent', 'popup' => 'producten', 'popupID' => '9'];
        $route = FormRoute::fromRequest();

        $this->assertNull($route->parentId);
        $this->assertEquals('9', $route->recordId);
    }

    /** parentIdString() returns '' for a null parent and the value otherwise. */
    public function testParentIdStringAccessor(): void
    {
        $_GET = ['form' => 'x'];
        $this->assertEquals('', FormRoute::fromRequest()->parentIdString());

        $_GET = ['form' => 'p', 'formID' => '1', 'popup' => 's', 'popupID' => '2'];
        $this->assertEquals('1', FormRoute::fromRequest()->parentIdString());
    }

    /** popupID='new' is case-insensitive ('NEW' also means new-record). */
    public function testPopupNewIsCaseInsensitive(): void
    {
        $_GET = ['form' => 'p', 'formID' => '1', 'popup' => 's', 'popupID' => 'NEW'];
        $route = FormRoute::fromRequest();

        $this->assertTrue($route->isNew);
        $this->assertNull($route->recordId);
    }

    /** view defaults to '' when the param is absent. */
    public function testViewDefaultsEmpty(): void
    {
        $_GET = ['form' => 'x', 'id' => '3'];
        $this->assertEquals('', FormRoute::fromRequest()->view);
    }

    /** A bogus numeric FormID that matches no JSON form leaves form ''. */
    public function testUnknownLegacyFormIdLeavesFormEmpty(): void
    {
        $_GET = ['FormID' => '999999999'];
        $route = FormRoute::fromRequest();
        $this->assertEquals('', $route->form);
    }

    /** The context of the test: a FormIdResolver that knows form 64 ('users') and 75 ('opleidingen'). */
    private function metFormIds(): void
    {
        $ctx = \Cma\Context::forTest();
        $ctx->useService(\Cma\FormIdResolver::class, new \Cma\FormIdResolver($ctx, static fn(int $id): ?string => [64 => 'users', 75 => 'opleidingen'][$id] ?? null));
        \Cma\Context::useCurrent($ctx);
    }

    public function testLegacyFormIdBecomesTheFormNameAndIsNotARecordId(): void
    {
        // FormID=64 without ID: the LIST of form users. Request::query() is case-insensitive, so formID (the record slug) used to read FormID=64
        // as record 64 of the form that FormID itself had just named.
        $this->metFormIds();
        $_GET = ['FormID' => '64'];
        $route = FormRoute::fromRequest();
        $this->assertSame('users', $route->form);
        $this->assertNull($route->recordId, 'een lijstlink opent geen record');
        $this->assertNull($route->unknownLegacyId);
        \Cma\Context::useCurrent(null);
    }

    public function testLegacyFormIdWithAnIdOpensThatRecord(): void
    {
        $this->metFormIds();
        $_GET = ['FormID' => '75', 'ID' => '12'];
        $route = FormRoute::fromRequest();
        $this->assertSame(['opleidingen', '12'], [$route->form, $route->recordId]);
        \Cma\Context::useCurrent(null);
    }

    public function testAFormNameKeepsFormIdAsTheRecordSlug(): void
    {
        $this->metFormIds();
        $_GET = ['form' => 'users', 'formID' => '64'];
        $route = FormRoute::fromRequest();
        $this->assertSame(['users', '64'], [$route->form, $route->recordId], 'met een naam is formID het record, zoals de schone URL /form/users/64');
        \Cma\Context::useCurrent(null);
    }

    public function testAnUnknownLegacyIdIsRememberedForA404(): void
    {
        $this->metFormIds();
        $_GET = ['FormID' => '999'];
        $route = FormRoute::fromRequest();
        $this->assertSame('', $route->form);
        $this->assertSame(999, $route->unknownLegacyId);
        $_GET = ['FormID' => 'abc'];
        $this->assertNull(FormRoute::fromRequest()->unknownLegacyId, 'geen id: gewoon geen formulier');
        \Cma\Context::useCurrent(null);
    }
}
