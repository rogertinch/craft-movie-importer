<?php

namespace tinch\movieimporter\web;

use Craft;
use craft\elements\Entry;
use craft\models\Section;
use craft\web\View;
use tinch\movieimporter\Plugin;
use tinch\movieimporter\web\assets\entryindex\EntryIndexAsset;

/**
 * Puts the "New entry from TMDB" entry point on the entries index.
 *
 * Registered against cp.layouts.elementindex, which is a *side-effect* hook,
 * not a markup hook: {% hook %} sits at line 3 of _layouts/elementindex.twig,
 * a template that extends _layouts/cp.twig, so a child template's body runs
 * before the parent renders and anything echoed here would land ahead of
 * <!DOCTYPE html> — never in the toolbar. Craft's own handler on this hook
 * (View::_prepareElementIndexVariables) likewise mutates context and returns
 * null. The button is therefore added client-side, which is also Craft's own
 * precedent: EntryIndex adds "New entry" via BaseElementIndex::addButton().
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
        // they all extend the same layout — and for element selector modals,
        // which are picking an existing entry rather than making one.
        if (($context['elementType'] ?? null) !== Entry::class) {
            return null;
        }

        if (($context['context'] ?? null) !== 'index') {
            return null;
        }

        $sectionId = Plugin::$plugin->getSettings()->defaultSectionId;

        if ($sectionId === null) {
            return null;
        }

        $section = Craft::$app->getEntries()->getSectionById($sectionId);

        if ($section === null) {
            return null;
        }

        // The same gate BaseController applies to every endpoint. A button that
        // leads to a 403 is a worse way to tell someone they lack permission
        // than not offering it.
        if (!Craft::$app->getUser()->checkPermission("saveEntries:{$section->uid}")) {
            return null;
        }

        return $section;
    }
}
