<?php

declare(strict_types=1);

namespace Drupal\byte_theme\Hook;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Breadcrumb\ChainBreadcrumbBuilderInterface;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\byte_theme\RenderCallbacks;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\node\NodeInterface;
use Drupal\Core\Template\Attribute;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Contains hook implementations for Byte Theme.
 */
final class ThemeHooks {

  private const DEFAULT_SHARE_IMAGE_USAGE_MODULE = 'byte_theme';

  private const DEFAULT_SHARE_IMAGE_USAGE_TYPE = 'theme_settings';

  private const DEFAULT_SHARE_IMAGE_USAGE_ID = 'default_share_image';

  private const ORIGINAL_DEFAULT_SHARE_IMAGE_FID = '#byte_theme_original_default_share_image_fid';

  use MessengerTrait;
  use StringTranslationTrait;

  /**
   * The Drupal root.
   */
  private static ?string $appRoot = NULL;

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly ThemeExtensionList $themeList,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'file.usage')] private readonly FileUsageInterface $fileUsage,
    private readonly RouteMatchInterface $routeMatch,
    private readonly TitleResolverInterface $titleResolver,
    private readonly ChainBreadcrumbBuilderInterface $breadcrumb,
    #[Autowire(param: 'app.root')] string $appRoot,
  ) {
    self::$appRoot ??= $appRoot;
  }

  /**
   * Implements hook_element_info_alter().
   */
  #[Hook('element_info_alter')]
  public function alterElementInfo(array &$info): void {
    $info['component']['#pre_render'][] = [RenderCallbacks::class, 'preRenderComponent'];
  }

  /**
   * Implements hook_library_info_alter().
   */
  #[Hook('library_info_alter')]
  public function alterLibraryInfo(array &$libraries, string $extension): void {
    $override = static function (string $name, string $replacement) use (&$libraries): void {
      $old_parents = ['global', 'css', 'theme', $name];
      $new_parents = [...array_slice($old_parents, 0, -1), $replacement];
      $css_settings = NestedArray::getValue($libraries, $old_parents);
      NestedArray::setValue($libraries, $new_parents, $css_settings);
      NestedArray::unsetValue($libraries, $old_parents);
    };
    if ($extension === 'byte_theme') {
      if (file_exists(self::$appRoot . '/theme.css')) {
        $override('src/theme.css', '/theme.css');
      }
      if (file_exists(self::$appRoot . '/fonts.css')) {
        $override('src/fonts.css', '/fonts.css');
      }
    }
  }

  /**
   * Implements template_preprocess_image_widget().
   */
  #[Hook('preprocess_image_widget')]
  public function preprocessImageWidget(array &$variables): void {
    $data = &$variables['data'];

    // This prevents image widget templates from rendering preview container
    // HTML to users that do not have permission to access these previews.
    // @todo revisit in https://drupal.org/node/953034
    // @todo revisit in https://drupal.org/node/3114318
    if (isset($data['preview']['#access']) && $data['preview']['#access'] === FALSE) {
      unset($data['preview']);
    }
  }

  /**
   * Implements template_preprocess_html().
   */
  #[Hook('preprocess_html')]
  public function preprocessHtml(array &$variables): void {
    // Get the theme base path for font preloading.
    $variables['byte_theme_path'] = $this->requestStack->getCurrentRequest()->getBasePath() . '/' . $this->themeList->getPath('byte_theme');

    // Sitewide DEFAULT social-share image (#142, port of Eduity #142). Editor-set
    // from the theme settings form (themeSettingsFormAlter below) as a managed
    // file, stored in byte_theme.settings:default_share_image. Resolve it to an
    // absolute URL and expose it as cd_default_share_image. Runs on EVERY route
    // (BEFORE the node-route guard below) because the homepage and most pages are
    // Canvas pages with no node context. When unset, the variable stays null and
    // html.html.twig falls back to the committed og-image.png — purely additive,
    // no regression. Per-post images (cd_meta_image, below) still win on blog
    // routes.
    $share_fid = theme_get_setting('default_share_image', 'byte_theme');
    if (is_array($share_fid)) {
      $share_fid = reset($share_fid);
    }
    if ($share_fid) {
      $share_file = $this->entityTypeManager->getStorage('file')->load((int) $share_fid);
      if ($share_file) {
        $variables['cd_default_share_image'] = \Drupal::service('file_url_generator')->generateAbsoluteString($share_file->getFileUri());
      }
    }

    // Per-node OG/Twitter meta values (#26). When the current route is a
    // node detail view, surface node-specific values to html.html.twig so
    // share cards reflect the post being viewed instead of the sitewide
    // default. Falls back to sitewide static values for Canvas pages,
    // which don't have a node context (per CLAUDE.md "OG/Twitter/JSON-LD/
    // Plausible all hardcoded in html.html.twig" gotcha).
    //
    // Bail out cheaply when not on a node route — preprocess_html runs on
    // every request including all Canvas pages, the homepage, /search,
    // /events, etc. Without this guard each cache miss spent extra work
    // on a parameter lookup + entity load that would never resolve to a
    // node anyway.
    if ($this->routeMatch->getRouteName() !== 'entity.node.canonical') {
      return;
    }
    $node = $this->routeMatch->getParameter('node');
    if (is_string($node) || is_numeric($node)) {
      $node = $this->entityTypeManager->getStorage('node')->load((int) $node);
    }
    if ($node instanceof NodeInterface) {
      $variables['cd_meta_title'] = $node->label();

      // Body field name varies by bundle.
      $body_field = match ($node->bundle()) {
        'blog' => 'field_content',
        'page' => 'body',
        default => NULL,
      };
      if ($body_field && $node->hasField($body_field) && !$node->get($body_field)->isEmpty()) {
        $raw = (string) $node->get($body_field)->value;
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($raw)));
        if (mb_strlen($text) > 200) {
          $text = mb_substr($text, 0, 197);
          $last_space = mb_strrpos($text, ' ');
          if ($last_space !== FALSE && $last_space > 100) {
            $text = mb_substr($text, 0, $last_space);
          }
          $text .= '…';
        }
        if ($text !== '') {
          $variables['cd_meta_description'] = $text;
        }
      }

      // Featured image (blog only currently).
      if ($node->bundle() === 'blog' && $node->hasField('field_featured_image') && !$node->get('field_featured_image')->isEmpty()) {
        $media = $node->get('field_featured_image')->entity;
        if ($media && $media->hasField('field_media_image') && !$media->get('field_media_image')->isEmpty()) {
          $file = $media->get('field_media_image')->entity;
          if ($file) {
            $variables['cd_meta_image'] = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
            $alt = $node->get('field_featured_image')->alt;
            $variables['cd_meta_image_alt'] = $alt ?: $node->label();
          }
        }
      }
    }
  }

  /**
   * Implements template_preprocess_page().
   */
  #[Hook('preprocess_page')]
  public function preprocessPage(array &$variables): void {
    // @see \Drupal\Core\Block\Plugin\Block\PageTitleBlock::build()
    $variables['title'] = [
      '#type' => 'page_title',
      '#title' => $variables['page']['#title'] ?? $this->titleResolver->getTitle(
        $this->requestStack->getCurrentRequest(),
        $this->routeMatch->getRouteObject(),
      ),
    ];

    // @see \Drupal\system\Plugin\Block\SystemBreadcrumbBlock::build()
    $variables['breadcrumb'] = $this->breadcrumb->build($this->routeMatch)
      ->toRenderable();

    $route_name = $this->routeMatch->getRouteName();
    if ($route_name === 'entity.canvas_page.canonical' || str_starts_with($this->routeMatch->getRouteObject()?->getPath() ?? '', '/canvas/')) {
      $variables['rendered_by_canvas'] = TRUE;
    }
    elseif ($route_name === 'entity.node.canonical') {
      $node = $this->routeMatch->getParameter('node');
      assert($node instanceof NodeInterface);

      $variables['rendered_by_canvas'] = (bool) $this->entityTypeManager->getStorage('content_template')
        ->getQuery()
        ->accessCheck(FALSE)
        ->count()
        ->condition('content_entity_type_id', 'node')
        ->condition('content_entity_type_bundle', $node->getType())
        ->condition('content_entity_type_view_mode', 'full')
        ->condition('status', TRUE)
        ->execute();
    }
    else {
      $variables['rendered_by_canvas'] = FALSE;
    }
  }

  /**
   * Implements template_preprocess_views_view().
   */
  #[Hook('preprocess_views_view')]
  public function preprocessView(array &$variables): void {
    // @see views_infinite_scroll_preprocess_views_view()
    $variables['content_attributes'] = (new Attribute(
      $variables['rows']['#theme_wrappers']['container']['#attributes'] ?? [],
    ))->addClass('view-content');
    unset($variables['rows']['#theme_wrappers']['container']);
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_system_theme_settings_alter')]
  public function themeSettingsFormAlter(array &$form): void {
    $message = $this->t("See <code>@path</code> to learn how to customize Byte's fonts, colors, and components.", [
      '@path' => $this->themeList->getPath('byte_theme') . '/CUSTOMIZING.md',
    ]);
    $this->messenger()->addMessage($message, 'info');

    // Default social-share image (#142, port of Eduity #142). The sitewide
    // og:image/twitter:image is otherwise hardcoded in html.html.twig (metatag's
    // tokens render empty on Canvas pages, so metatag's global defaults are
    // disabled). This managed_file field lets an editor set the default share
    // image from the admin — alongside the logo — without touching code. Blog
    // posts still override it with their own featured image (see preprocessHtml).
    // Stored as a file id in byte_theme.settings:default_share_image; resolved to
    // a URL in preprocessHtml. Keep the original id on the form so the submit
    // handler can reconcile file usage when an editor replaces or removes it
    // (#336). The root property survives managed_file's AJAX form rebuilds.
    $default_share_image_fid = self::normalizeFileId(theme_get_setting('default_share_image', 'byte_theme'));
    $form[self::ORIGINAL_DEFAULT_SHARE_IMAGE_FID] = $default_share_image_fid;
    $form['byte_theme_share'] = [
      '#type' => 'details',
      '#title' => $this->t('Social share image'),
      '#open' => TRUE,
    ];
    $form['byte_theme_share']['default_share_image'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Default social share image'),
      '#description' => $this->t('Shown when the site is shared on social media or messaging apps — the default for the homepage and any page without its own image. Recommended size: 1200×630 pixels. Blog posts automatically use their own featured image instead.'),
      '#upload_location' => 'public://',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg webp'],
      ],
      '#default_value' => $default_share_image_fid === NULL ? [] : [$default_share_image_fid],
    ];
    $form['#submit'][] = self::class . ':themeSettingsFormSubmit';
  }

  /**
   * Persists and reconciles the default social-share managed file (#336).
   */
  public function themeSettingsFormSubmit(array &$form, FormStateInterface $form_state): void {
    $old_fid = self::normalizeFileId($form[self::ORIGINAL_DEFAULT_SHARE_IMAGE_FID] ?? NULL);
    $new_fid = self::normalizeFileId($form_state->getValue('default_share_image', []));

    // Saving an unchanged pre-fix setting repairs its missing usage without
    // incrementing an existing usage count on every settings-form submission.
    if ($new_fid === $old_fid) {
      if ($new_fid !== NULL) {
        $this->ensureDefaultShareImageUsage($new_fid);
      }
      return;
    }

    // Register the replacement before releasing the old file. If a stale or
    // otherwise invalid fid reaches this point, retain the old usage so a failed
    // replacement cannot make the last valid file eligible for cleanup.
    if ($new_fid !== NULL && !$this->ensureDefaultShareImageUsage($new_fid)) {
      return;
    }

    if ($old_fid === NULL) {
      return;
    }

    $old_file = $this->entityTypeManager->getStorage('file')->load($old_fid);
    if ($old_file instanceof FileInterface) {
      $this->fileUsage->delete(
        $old_file,
        self::DEFAULT_SHARE_IMAGE_USAGE_MODULE,
        self::DEFAULT_SHARE_IMAGE_USAGE_TYPE,
        self::DEFAULT_SHARE_IMAGE_USAGE_ID,
        0,
      );
    }
  }

  /**
   * Ensures the configured file has one permanent theme-settings usage.
   */
  private function ensureDefaultShareImageUsage(int $fid): bool {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof FileInterface) {
      return FALSE;
    }

    $usage = $this->fileUsage->listUsage($file);
    $usage_count = $usage[self::DEFAULT_SHARE_IMAGE_USAGE_MODULE][self::DEFAULT_SHARE_IMAGE_USAGE_TYPE][self::DEFAULT_SHARE_IMAGE_USAGE_ID] ?? 0;
    if ($usage_count < 1) {
      // FileUsageInterface::add() records the reference and makes temporary
      // managed files permanent in Drupal's database backend.
      $this->fileUsage->add(
        $file,
        self::DEFAULT_SHARE_IMAGE_USAGE_MODULE,
        self::DEFAULT_SHARE_IMAGE_USAGE_TYPE,
        self::DEFAULT_SHARE_IMAGE_USAGE_ID,
      );
    }
    elseif (!$file->isPermanent()) {
      // Repair inconsistent legacy state without inflating the usage count.
      $file->setPermanent();
      $file->save();
    }

    return TRUE;
  }

  /**
   * Normalizes managed_file's array value and legacy scalar settings.
   */
  private static function normalizeFileId(mixed $value): ?int {
    if (is_array($value)) {
      $value = reset($value);
    }

    if (!is_numeric($value) || (int) $value < 1) {
      return NULL;
    }

    return (int) $value;
  }

}
