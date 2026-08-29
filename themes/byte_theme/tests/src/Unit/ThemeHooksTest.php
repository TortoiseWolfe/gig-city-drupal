<?php

declare(strict_types=1);

namespace Drupal\Tests\byte_theme\Unit;

use Drupal\byte_theme\Hook\ThemeHooks;
use Drupal\Core\Breadcrumb\ChainBreadcrumbBuilderInterface;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Unit tests for the default social-share managed-file lifecycle (#336).
 *
 * @group byte_theme
 * @coversDefaultClass \Drupal\byte_theme\Hook\ThemeHooks
 */
#[AllowMockObjectsWithoutExpectations]
class ThemeHooksTest extends TestCase {

  protected function tearDown(): void {
    unset($GLOBALS['byte_theme_test_theme_settings']);
    parent::tearDown();
  }

  /**
   * The settings form stores the old fid and registers an instance callback.
   *
   * @covers ::themeSettingsFormAlter
   */
  public function testThemeSettingsFormRegistersManagedFileSubmit(): void {
    $GLOBALS['byte_theme_test_theme_settings']['default_share_image'] = '33';

    $storage = $this->createMock(EntityStorageInterface::class);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addMessage');
    $hooks = $this->createThemeHooks($storage, $file_usage, $messenger);

    $form = [];
    $hooks->themeSettingsFormAlter($form);

    $this->assertSame(33, $form['#byte_theme_original_default_share_image_fid']);
    $this->assertSame([33], $form['byte_theme_share']['default_share_image']['#default_value']);
    $this->assertContains(ThemeHooks::class . ':themeSettingsFormSubmit', $form['#submit']);
  }

  /**
   * A new upload receives one usage, which makes it permanent in Drupal core.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testNewUploadAddsUsage(): void {
    $file = $this->createMock(FileInterface::class);
    $storage = $this->storageFor([44 => $file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->once())
      ->method('listUsage')
      ->with($file)
      ->willReturn([]);
    $file_usage->expects($this->once())
      ->method('add')
      ->with($file, 'byte_theme', 'theme_settings', 'default_share_image');
    $file_usage->expects($this->never())->method('delete');

    $this->submit($storage, $file_usage, NULL, [44]);
  }

  /**
   * Saving a pre-fix fid repairs its missing usage without changing the fid.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testUnchangedLegacyFileAddsMissingUsage(): void {
    $file = $this->createMock(FileInterface::class);
    $storage = $this->storageFor([33 => $file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->once())->method('listUsage')->with($file)->willReturn([]);
    $file_usage->expects($this->once())
      ->method('add')
      ->with($file, 'byte_theme', 'theme_settings', 'default_share_image');
    $file_usage->expects($this->never())->method('delete');

    $this->submit($storage, $file_usage, 33, [33]);
  }

  /**
   * Repeated saves do not inflate an existing file-usage count.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testUnchangedFileDoesNotInflateUsage(): void {
    $file = $this->createMock(FileInterface::class);
    $file->expects($this->once())->method('isPermanent')->willReturn(TRUE);
    $file->expects($this->never())->method('setPermanent');
    $file->expects($this->never())->method('save');
    $storage = $this->storageFor([33 => $file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->once())
      ->method('listUsage')
      ->with($file)
      ->willReturn($this->usageMap(1));
    $file_usage->expects($this->never())->method('add');
    $file_usage->expects($this->never())->method('delete');

    $this->submit($storage, $file_usage, 33, [33]);
  }

  /**
   * An inconsistent temporary file with usage is repaired without a new count.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testTemporaryFileWithUsageIsMadePermanent(): void {
    $file = $this->createMock(FileInterface::class);
    $file->expects($this->once())->method('isPermanent')->willReturn(FALSE);
    $file->expects($this->once())->method('setPermanent');
    $file->expects($this->once())->method('save');
    $storage = $this->storageFor([33 => $file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->once())->method('listUsage')->willReturn($this->usageMap(1));
    $file_usage->expects($this->never())->method('add');
    $file_usage->expects($this->never())->method('delete');

    $this->submit($storage, $file_usage, 33, [33]);
  }

  /**
   * Replacement registers the new file before releasing the old reference.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testReplacementAddsNewUsageBeforeDeletingOldUsage(): void {
    $old_file = $this->createMock(FileInterface::class);
    $new_file = $this->createMock(FileInterface::class);
    $storage = $this->storageFor([11 => $old_file, 22 => $new_file]);
    $operations = [];
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->once())->method('listUsage')->with($new_file)->willReturn([]);
    $file_usage->expects($this->once())
      ->method('add')
      ->with($new_file, 'byte_theme', 'theme_settings', 'default_share_image')
      ->willReturnCallback(static function () use (&$operations): void {
        $operations[] = 'add new';
      });
    $file_usage->expects($this->once())
      ->method('delete')
      ->with($old_file, 'byte_theme', 'theme_settings', 'default_share_image', 0)
      ->willReturnCallback(static function () use (&$operations): void {
        $operations[] = 'delete old';
      });

    $this->submit($storage, $file_usage, 11, [22]);
    $this->assertSame(['add new', 'delete old'], $operations);
  }

  /**
   * Clearing the setting releases only the theme's exact old usage.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testRemovalDeletesOldUsage(): void {
    $old_file = $this->createMock(FileInterface::class);
    $storage = $this->storageFor([11 => $old_file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->never())->method('listUsage');
    $file_usage->expects($this->never())->method('add');
    $file_usage->expects($this->once())
      ->method('delete')
      ->with($old_file, 'byte_theme', 'theme_settings', 'default_share_image', 0);

    $this->submit($storage, $file_usage, 11, []);
  }

  /**
   * A missing replacement never releases the last valid old usage.
   *
   * @covers ::themeSettingsFormSubmit
   */
  public function testMissingReplacementRetainsOldUsage(): void {
    $old_file = $this->createMock(FileInterface::class);
    $storage = $this->storageFor([11 => $old_file]);
    $file_usage = $this->createMock(FileUsageInterface::class);
    $file_usage->expects($this->never())->method('listUsage');
    $file_usage->expects($this->never())->method('add');
    $file_usage->expects($this->never())->method('delete');

    $this->submit($storage, $file_usage, 11, [99]);
  }

  /**
   * Invokes the submit handler with the supplied original and submitted fids.
   */
  private function submit(EntityStorageInterface $storage, FileUsageInterface $file_usage, ?int $old_fid, array $new_fids): void {
    $form = ['#byte_theme_original_default_share_image_fid' => $old_fid];
    $form_state = new FormState();
    $form_state->setValue('default_share_image', $new_fids);
    $this->createThemeHooks($storage, $file_usage)
      ->themeSettingsFormSubmit($form, $form_state);
  }

  /**
   * Creates a file storage that resolves entities from an fid map.
   */
  private function storageFor(array $files): EntityStorageInterface {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(
      static fn($fid): ?FileInterface => $files[(int) $fid] ?? NULL,
    );
    return $storage;
  }

  /**
   * Creates the exact usage tuple maintained by ThemeHooks.
   */
  private function usageMap(int $count): array {
    return [
      'byte_theme' => [
        'theme_settings' => [
          'default_share_image' => $count,
        ],
      ],
    ];
  }

  /**
   * Builds ThemeHooks with mocks for dependencies unrelated to file lifecycle.
   */
  private function createThemeHooks(EntityStorageInterface $storage, FileUsageInterface $file_usage, ?MessengerInterface $messenger = NULL): ThemeHooks {
    $theme_list = $this->createMock(ThemeExtensionList::class);
    $theme_list->method('getPath')->with('byte_theme')->willReturn('themes/contrib/byte_theme');

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('file')->willReturn($storage);

    $hooks = new ThemeHooks(
      new RequestStack(),
      $theme_list,
      $entity_type_manager,
      $file_usage,
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(TitleResolverInterface::class),
      $this->createMock(ChainBreadcrumbBuilderInterface::class),
      '/var/www/html/web',
    );
    $hooks->setMessenger($messenger ?? $this->createMock(MessengerInterface::class));
    $hooks->setStringTranslation($this->createMock(TranslationInterface::class));
    return $hooks;
  }

}
