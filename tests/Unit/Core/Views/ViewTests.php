<?php

/**
 * Tests for View template manager
 *
 * @package FoldSnap\Tests\Unit\Core\Views
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Views;

use FoldSnap\Core\Views\View;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class ViewTests extends WP_UnitTestCase
{
    private View $view;

    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->view = View::getInstance();
        $this->resetGlobalData();
        $this->resetRenderData();
        View::setStripSpaces(false);
    }

    /**
     * Tear down test environment
     *
     * @return void
     */
    public function tearDown(): void
    {
        $this->resetGlobalData();
        $this->resetRenderData();
        View::setStripSpaces(false);
        parent::tearDown();
    }

    /**
     * Test getInstance returns same instance
     *
     * @return void
     */
    public function test_getInstance_returns_same_instance(): void
    {
        $this->assertSame(View::getInstance(), View::getInstance());
    }

    /**
     * Test setGlobalValue and getGlobalValue
     *
     * @return void
     */
    public function test_setGlobalValue_and_getGlobalValue(): void
    {
        $this->view->setGlobalValue('key', 'value');

        $this->assertSame('value', $this->view->getGlobalValue('key'));
    }

    /**
     * Test getGlobalValue returns default when not set
     *
     * @return void
     */
    public function test_getGlobalValue_returns_default_when_not_set(): void
    {
        $this->assertNull($this->view->getGlobalValue('missing'));
        $this->assertSame('fallback', $this->view->getGlobalValue('missing', 'fallback'));
    }

    /**
     * Test hasGlobalValue
     *
     * @return void
     */
    public function test_hasGlobalValue(): void
    {
        $this->assertFalse($this->view->hasGlobalValue('key'));

        $this->view->setGlobalValue('key', 'val');

        $this->assertTrue($this->view->hasGlobalValue('key'));
    }

    /**
     * Test unsetGlobalValue removes key
     *
     * @return void
     */
    public function test_unsetGlobalValue_removes_key(): void
    {
        $this->view->setGlobalValue('key', 'val');
        $this->view->unsetGlobalValue('key');

        $this->assertFalse($this->view->hasGlobalValue('key'));
    }

    /**
     * Test unsetGlobalValue does nothing for missing key
     *
     * @return void
     */
    public function test_unsetGlobalValue_does_nothing_for_missing_key(): void
    {
        $this->view->unsetGlobalValue('nonexistent');

        $this->assertFalse($this->view->hasGlobalValue('nonexistent'));
    }

    /**
     * Test updateGlobalData merges data
     *
     * @return void
     */
    public function test_updateGlobalData_merges_data(): void
    {
        $this->view->setGlobalValue('existing', 'old');
        $this->view->updateGlobalData(['existing' => 'new', 'added' => 'yes']);

        $this->assertSame('new', $this->view->getGlobalValue('existing'));
        $this->assertSame('yes', $this->view->getGlobalValue('added'));
    }

    /**
     * Test getGlobalData returns all
     *
     * @return void
     */
    public function test_getGlobalData_returns_all(): void
    {
        $this->view->setGlobalValue('a', 1);
        $this->view->setGlobalValue('b', 2);

        $data = $this->view->getGlobalData();

        $this->assertSame(1, $data['a']);
        $this->assertSame(2, $data['b']);
    }

    /**
     * Test tplFileToHookSlug converts separators
     *
     * @return void
     */
    public function test_tplFileToHookSlug_converts_separators(): void
    {
        $this->assertSame('path_to_template_php', View::tplFileToHookSlug('path/to/template.php'));
        $this->assertSame('back_slash_path', View::tplFileToHookSlug('back\\slash\\path'));
    }

    /**
     * Test getDataHook returns prefixed slug
     *
     * @return void
     */
    public function test_getDataHook_returns_prefixed_slug(): void
    {
        $hook = View::getDataHook('page/header');

        $this->assertSame('foldsnap_template_data_page_header', $hook);
    }

    /**
     * Test getRenderHook returns prefixed slug
     *
     * @return void
     */
    public function test_getRenderHook_returns_prefixed_slug(): void
    {
        $hook = View::getRenderHook('page/header');

        $this->assertSame('foldsnap_template_render_page_header', $hook);
    }

    /**
     * Test getInputName without subindex
     *
     * @return void
     */
    public function test_getInputName_without_subindex(): void
    {
        $this->assertSame('foldsnap_input_myfield', View::getInputName('myfield'));
    }

    /**
     * Test getInputName with subindex
     *
     * @return void
     */
    public function test_getInputName_with_subindex(): void
    {
        $this->assertSame('foldsnap_input_myfield_sub', View::getInputName('myfield', 'sub'));
    }

    /**
     * Test getInputId matches getInputName
     *
     * @return void
     */
    public function test_getInputId_matches_getInputName(): void
    {
        $this->assertSame(
            View::getInputName('field', 'idx'),
            View::getInputId('field', 'idx')
        );
    }

    /**
     * Test render returns template content when echo false
     *
     * @return void
     */
    public function test_render_returns_template_content_when_echo_false(): void
    {
        $tplDir  = FOLDSNAP_PATH . '/views/';
        $tplFile = $tplDir . '_test_unit.php';

        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0777, true);
        }

        file_put_contents($tplFile, '<div>hello</div>');

        try {
            $result = $this->view->render('_test_unit', [], false);

            $this->assertSame('<div>hello</div>', $result);
        } finally {
            @unlink($tplFile);
        }
    }

    /**
     * Test render strips spaces between tags when enabled
     *
     * @return void
     */
    public function test_render_strips_spaces_between_tags_when_enabled(): void
    {
        $tplDir  = FOLDSNAP_PATH . '/views/';
        $tplFile = $tplDir . '_test_strip.php';

        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0777, true);
        }

        file_put_contents($tplFile, "<div>  \n  </div>  \n  <span>ok</span>");

        try {
            View::setStripSpaces(true);
            $result = $this->view->render('_test_strip', [], false);

            $this->assertSame('<div></div><span>ok</span>', $result);
        } finally {
            @unlink($tplFile);
        }
    }

    /**
     * Templates retrieve render arguments through the singleton without an injected alias.
     *
     * @return void
     */
    public function test_template_reads_args_through_singleton_without_injected_view(): void
    {
        $tplDir  = FOLDSNAP_PATH . '/views/';
        $tplFile = $tplDir . '_test_args.php';

        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0777, true);
        }

        file_put_contents(
            $tplFile,
            '<?php use FoldSnap\Core\Views\View; '
            . 'if (isset($view)) { throw new RuntimeException("Unexpected view injection."); } '
            . '$view = View::getInstance(); echo esc_html($view->getDataValueString("name")); ?>'
        );

        try {
            $result = $this->view->render('_test_args', ['name' => 'World'], false);

            $this->assertSame('World', $result);
        } finally {
            @unlink($tplFile);
        }
    }

    /**
     * Test render shows error for missing template
     *
     * @return void
     */
    public function test_render_shows_error_for_missing_template(): void
    {
        $result = $this->view->render('nonexistent_template_xyz', [], false);

        $this->assertStringContainsString('FILE TPL NOT FOUND', $result);
    }

    /**
     * Test getDataValueInt returns default without render context
     *
     * @return void
     */
    public function test_getDataValueInt_returns_default_without_render_context(): void
    {
        $this->assertSame(0, $this->view->getDataValueInt('missing'));
        $this->assertSame(42, $this->view->getDataValueInt('missing', 42));
    }

    /**
     * Test getDataValueString returns default without render context
     *
     * @return void
     */
    public function test_getDataValueString_returns_default_without_render_context(): void
    {
        $this->assertSame('', $this->view->getDataValueString('missing'));
        $this->assertSame('def', $this->view->getDataValueString('missing', 'def'));
    }

    /**
     * Test getDataValueBool returns default without render context
     *
     * @return void
     */
    public function test_getDataValueBool_returns_default_without_render_context(): void
    {
        $this->assertFalse($this->view->getDataValueBool('missing'));
        $this->assertTrue($this->view->getDataValueBool('missing', true));
    }

    /**
     * Test getDataValueArray returns default without render context
     *
     * @return void
     */
    public function test_getDataValueArray_returns_default_without_render_context(): void
    {
        $this->assertSame([], $this->view->getDataValueArray('missing'));
    }

    /**
     * Test getDataValueFloat returns default without render context
     *
     * @return void
     */
    public function test_getDataValueFloat_returns_default_without_render_context(): void
    {
        $this->assertSame(0.0, $this->view->getDataValueFloat('missing'));
    }

    /**
     * Test dataValueExists returns false without render context
     *
     * @return void
     */
    public function test_dataValueExists_returns_false_without_render_context(): void
    {
        $this->assertFalse($this->view->dataValueExists('anything'));
    }

    /**
     * Test getDataValueIntRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueIntRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueIntRequired('missing');
    }

    /**
     * Test getDataValueStringRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueStringRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueStringRequired('missing');
    }

    /**
     * Test getDataValueBoolRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueBoolRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueBoolRequired('missing');
    }

    /**
     * Test getDataValueArrayRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueArrayRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueArrayRequired('missing');
    }

    /**
     * Test getDataValueFloatRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueFloatRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueFloatRequired('missing');
    }

    /**
     * Test getDataValueObjRequired throws when missing
     *
     * @return void
     */
    public function test_getDataValueObjRequired_throws_when_missing(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getDataValueObjRequired('missing', \stdClass::class);
    }

    /**
     * Test actionExists returns false without render context
     *
     * @return void
     */
    public function test_actionExists_returns_false_without_render_context(): void
    {
        $this->assertFalse($this->view->actionExists('any_action'));
    }

    /**
     * Test getAction throws when not in render
     *
     * @return void
     */
    public function test_getAction_throws_when_not_in_render(): void
    {
        $this->expectException(\Exception::class);

        $this->view->getAction('any_action');
    }

    /**
     * Test renderJson returns json encoded template
     *
     * @return void
     */
    public function test_renderJson_returns_json_encoded_template(): void
    {
        $tplDir  = FOLDSNAP_PATH . '/views/';
        $tplFile = $tplDir . '_test_json.php';

        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0777, true);
        }

        file_put_contents($tplFile, '<b>test</b>');

        try {
            $result = $this->view->renderJson('_test_json', [], false);

            $this->assertSame('"<b>test<\/b>"', $result);
            $this->expectOutputString('"<b>test<\/b>"');
            $this->assertSame('', $this->view->renderJson('_test_json'));
        } finally {
            @unlink($tplFile);
        }
    }

    /**
     * Test renderEscAttr returns escaped template
     *
     * @return void
     */
    public function test_renderEscAttr_returns_escaped_template(): void
    {
        $tplDir  = FOLDSNAP_PATH . '/views/';
        $tplFile = $tplDir . '_test_escattr.php';

        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0777, true);
        }

        file_put_contents($tplFile, 'value="test"');

        try {
            $result = $this->view->renderEscAttr('_test_escattr', [], false);

            $this->assertSame('value=&quot;test&quot;', $result);
            $this->expectOutputString('value=&quot;test&quot;');
            $this->assertSame('', $this->view->renderEscAttr('_test_escattr'));
        } finally {
            @unlink($tplFile);
        }
    }

    /**
     * Reset global data via reflection
     *
     * @return void
     */
    private function resetGlobalData(): void
    {
        ReflectionTestHelper::setProperty($this->view, 'globalData', []);
    }

    /**
     * Reset render data via reflection
     *
     * @return void
     */
    private function resetRenderData(): void
    {
        ReflectionTestHelper::setProperty($this->view, 'renderData', null);
    }
}
