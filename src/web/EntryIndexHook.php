<?php

namespace tinch\movieimporter\web;

use Craft;
use tinch\movieimporter\services\ImportAccess;
use craft\elements\Entry;
use craft\models\Section;
use craft\web\View;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\entryindex\EntryIndexAsset;

/**
 * Puts the "New Movie Import entry" entry point on the entries index.
 *
 * Registered against cp.layouts.elementindex, which is a *side-effect* hook,
 * not a markup hook: {% hook %} sits at line 3 of _layouts/elementindex.twig,
 * a template that extends _layouts/cp.twig, so a child template's body runs
 * before the parent renders and anything echoed here would land ahead of
 * <!DOCTYPE html> — never in the toolbar. Craft's own handler on this hook
 * (View::_prepareElementIndexVariables) likewise mutates context and returns
 * null. The button is therefore added client-side, which is also Craft's own
 * precedent: EntryIndex adds "New entry" via BaseElementIndex::addButton().
 *
 * What actually keeps this off the assets/categories/users indexes and out of
 * element selector modals — corrected after code review, which traced Craft's
 * own source rather than assuming (vendor/craftcms/cms/src/web/View.php):
 * - The `elementType` check in destinationFor() is what excludes the other
 *   three element-type indexes; they extend the same layout and fire this
 *   same hook.
 *   Modals do *not* need excluding by context: only four templates extend
 *   _layouts/elementindex — templates/entries/index.twig, categories/_index.twig,
 *   users/_index.twig, assets/_index.twig — and all four are full-page
 *   indexes. Element selector modals are assembled client-side from
 *   element-indexes/* JSON responses and never render this layout, so this
 *   hook never fires for one at all.
 * - Craft registers its own handler on this exact hook inside `View::init()`
 *   (View.php:380). `hook()` appends and `invokeHook()` iterates in
 *   registration order, so Craft's handler always runs before ours and
 *   unconditionally sets `$context['context'] = 'index'`
 *   (`_prepareElementIndexVariables()`, View.php:2656) — by the time
 *   destinationFor() runs, that key is always 'index' already. The
 *   `context !== 'index'` guard is kept anyway as defence-in-depth against a
 *   context this hook doesn't fire under today (an embedded index, say), not
 *   because it does anything on the live path. Note also that Craft's own
 *   handler reads `$context['elementType']` with no null-coalesce
 *   (View.php:2653) — a context missing that key fatals inside Craft's
 *   handler before ours ever runs, so destinationFor()'s own null-coalesce on
 *   `elementType` is likewise defence-in-depth for direct calls (as the tests
 *   make), not a case production traffic can reach.
 */
class EntryIndexHook
{
    /**
     * The registered callback. Returns null: see the class docblock.
     *
     * @param array $context The template context, passed by reference by
     *                       craft\web\View::invokeHook().
     */
    public function handle(array &$context): ?string
    {
        $section = $this->destinationFor($context);

        if ($section === null) {
            return null;
        }

        $view = Craft::$app->getView();
        $view->registerAssetBundle(EntryIndexAsset::class);

        // POS_END rather than an AJAX action: the mount is one small partial
        // rendered through the same path the nav page uses, so there is no
        // fetch, no CSRF and no error branch to get wrong. It is inert until
        // cloned — see _index-slideout.twig.
        $view->registerHtml(
            $view->renderTemplate('movie-importer/_index-slideout', [
                'sectionHandle' => $section->handle,
                'siteWarnings' => ImportAccess::siteWarnings(Plugin::$plugin->getSettings()->resolved()),
            ], View::TEMPLATE_MODE_CP),
            View::POS_END,
        );

        return null;
    }

    /**
     * The section this index should offer to import into, or null if it should
     * offer nothing.
     *
     * Every decision lives here rather than in handle(), because handle()
     * cannot be exercised by the integration suite: registering the bundle
     * pulls in CpAsset, which asks the request for the client OS, and the
     * suite boots a console app.
     */
    public function destinationFor(array $context): ?Section
    {
        // This hook fires for the assets, categories and users indexes too —
        // they all extend the same layout — so elementType is the check doing
        // the real exclusion work. See the class docblock for why element
        // selector modals need no exclusion here at all: they never render
        // this layout in the first place.
        if (($context['elementType'] ?? null) !== Entry::class) {
            return null;
        }

        // Defence-in-depth, not a live path: Craft's own handler on this same
        // hook (registered first, see the class docblock) always sets
        // $context['context'] = 'index' before ours runs, so this can never
        // actually return null today. Kept for a future context (an embedded
        // index, say) this hook doesn't fire under yet.
        if (($context['context'] ?? null) !== 'index') {
            return null;
        }

        $settings = Plugin::$plugin->getSettings()->resolved();
        $sectionId = $settings->defaultSectionId;
        if ($sectionId === null || ImportAccess::setupIssue($settings)) {
            return null;
        }

        $section = Craft::$app->getEntries()->getSectionById($sectionId);

        if ($section === null) {
            return null;
        }

        // The same gate BaseController applies to every endpoint. A button that
        // leads to a 403 is a worse way to tell someone they lack permission
        // than not offering it.
        if (!ImportAccess::allowed(Craft::$app->getUser()->getIdentity(), $section)) {
            return null;
        }

        return $section;
    }
}
