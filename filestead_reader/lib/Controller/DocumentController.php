<?php

/**
 * SPDX-FileCopyrightText: 2026 Razluhk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\FilesteadReader\Controller;

use OCA\FilesteadReader\AppInfo\Application;
use OCA\FilesteadReader\Http\SandboxPolicy;
use OCA\FilesteadReader\Service\HtmlSanitizer;
use OCA\FilesteadReader\Service\MarkdownRenderer;
use OCA\FilesteadReader\Service\MarkdownStylesheet;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Serves the document that the viewer iframe points at.
 *
 * Every response of this controller carries the sandbox policy, including the
 * error pages, because the endpoint is reachable as a top level navigation.
 */
final class DocumentController extends Controller {
    /** HTML modes. */
    public const MODE_ORIGINAL = 'original';
    public const MODE_CLEAN = 'clean';

    /** Markdown modes. */
    public const MODE_RENDERED = 'rendered';
    public const MODE_SOURCE = 'source';

    private const HTML_MODES = [self::MODE_ORIGINAL, self::MODE_CLEAN];
    private const MARKDOWN_MODES = [self::MODE_RENDERED, self::MODE_SOURCE];

    public function __construct(
        string $appName,
        IRequest $request,
        private readonly IRootFolder $rootFolder,
        private readonly IUserSession $userSession,
        private readonly HtmlSanitizer $sanitizer,
        private readonly MarkdownRenderer $markdownRenderer,
        private readonly IL10N $l,
        private readonly IAppManager $appManager,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(string $fileId, string $mode = '', string $theme = ''): DataDisplayResponse {
        $numericFileId = $this->parseFileId($fileId);
        if ($numericFileId === null) {
            return $this->errorPage($this->l->t('Invalid file reference.'), Http::STATUS_BAD_REQUEST);
        }

        $user = $this->userSession->getUser();
        if ($user === null) {
            return $this->errorPage($this->l->t('Login required.'), Http::STATUS_UNAUTHORIZED);
        }

        // Resolving through the user folder is what limits the endpoint to
        // files this user may actually read.
        try {
            $nodes = $this->rootFolder
                ->getUserFolder($user->getUID())
                ->getById($numericFileId);
        } catch (NotFoundException) {
            return $this->errorPage($this->l->t('File not found.'), Http::STATUS_NOT_FOUND);
        }

        $file = $this->selectSupportedFile($nodes);
        if ($file === null) {
            return $this->errorPage($this->l->t('File not found.'), Http::STATUS_NOT_FOUND);
        }

        // Which modes exist depends on the file type, so the mode can only be
        // judged once we know what we are looking at.
        $isMarkdown = in_array($file->getMimeType(), Application::MARKDOWN_MIMES, true);
        $allowedModes = $isMarkdown ? self::MARKDOWN_MODES : self::HTML_MODES;
        if ($mode === '') {
            $mode = $allowedModes[0];
        }
        if (!in_array($mode, $allowedModes, true)) {
            return $this->errorPage($this->l->t('Unknown display mode.'), Http::STATUS_BAD_REQUEST);
        }

        if ($file->getSize() > Application::MAX_DOCUMENT_BYTES) {
            return $this->errorPage(
                $this->l->t('The file is larger than 5 MB and is not displayed.'),
                Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
            );
        }

        // An unknown or missing theme falls back to light rather than failing;
        // the value comes from the browser and is not worth an error page.
        // Normalized before the etag, which must describe what is rendered.
        if (!MarkdownStylesheet::isKnownTheme($theme)) {
            $theme = MarkdownStylesheet::THEME_LIGHT;
        }

        // These modes are a pure function of the file itself, so an unchanged
        // file is answered with 304 instead of being rendered again. The
        // rendered Markdown mode is deliberately not among them: it also
        // depends on the images it embeds, and their file ids are only known
        // once the document has been parsed. An etag built before that would
        // keep serving a page whose pictures have since changed or gone.
        $etag = in_array($mode, [self::MODE_ORIGINAL, self::MODE_CLEAN, self::MODE_SOURCE], true)
            ? $this->documentEtag($file, $mode, $theme)
            : null;
        if ($etag !== null && str_contains($this->request->getHeader('If-None-Match'), $etag)) {
            // The same content type as the 200 would carry: a 304 updates what
            // the browser has stored, and the original mode leaves the charset
            // to the document itself.
            $type = $mode === self::MODE_ORIGINAL ? 'text/html' : 'text/html; charset=utf-8';

            return $this->page('', Http::STATUS_NOT_MODIFIED, $type, $etag);
        }

        try {
            $content = $file->getContent();
        } catch (NotPermittedException | NotFoundException) {
            return $this->errorPage($this->l->t('The file could not be read.'), Http::STATUS_NOT_FOUND);
        }

        // The size above was the one the storage reported. What was actually
        // read is what goes into the parser, so that is what has to hold.
        if (strlen($content) > Application::MAX_DOCUMENT_BYTES) {
            return $this->errorPage(
                $this->l->t('The file is larger than 5 MB and is not displayed.'),
                Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
            );
        }

        // Whatever the renderers may throw, this endpoint has to answer with
        // the sandbox headers on it: it is reachable as a top level
        // navigation, and a framework error page here would be a page of our
        // own origin without them.
        try {
            if ($isMarkdown) {
                return $this->markdownPage($file, $content, $mode, $theme, $user->getUID(), $etag);
            }

            if ($mode === self::MODE_CLEAN) {
                return $this->page(
                    $this->sanitizer->sanitizeDocument($content, $file->getName()),
                    Http::STATUS_OK,
                    'text/html; charset=utf-8',
                    $etag,
                );
            }
        } catch (Throwable $error) {
            $this->logger->error('Rendering the document failed', [
                'app' => Application::APP_ID,
                'exception' => $error,
                'fileId' => $file->getId(),
                'mode' => $mode,
            ]);

            return $this->errorPage(
                $this->l->t('This file could not be displayed.'),
                Http::STATUS_INTERNAL_SERVER_ERROR,
            );
        }

        // Original mode passes the bytes through untouched and deliberately
        // sends no charset, so the document's own meta declaration wins.
        return $this->page($content, Http::STATUS_OK, 'text/html', $etag);
    }

    /**
     * @return string everything the rendered bytes depend on, hashed: the
     *                file's own etag and id, mode and theme, the app version
     *                (rendering changes with it) and the language of the
     *                strings baked into the page.
     */
    private function documentEtag(File $file, string $mode, string $theme): string {
        return sha1(implode("\0", [
            $file->getEtag(),
            (string)$file->getId(),
            $mode,
            $theme,
            $this->appManager->getAppVersion(Application::APP_ID),
            $this->l->getLanguageCode(),
        ]));
    }

    private function markdownPage(
        File $file,
        string $content,
        string $mode,
        string $theme,
        string $uid,
        ?string $etag,
    ): DataDisplayResponse {
        if ($mode === self::MODE_SOURCE) {
            return $this->page(
                $this->markdownRenderer->renderSource($content, $file->getName(), $theme),
                Http::STATUS_OK,
                'text/html; charset=utf-8',
                $etag,
            );
        }

        // Images are looked up relative to the document, bounded by the user's
        // own folder. A failure to determine either simply disables them.
        $userFolder = null;
        $documentFolder = null;
        try {
            $userFolder = $this->rootFolder->getUserFolder($uid);
            $documentFolder = $file->getParent();
        } catch (NotFoundException | NotPermittedException) {
            // What failed stays null; the renderer only resolves images when
            // both folders are present, so this render just goes without them.
        }

        return $this->page(
            $this->markdownRenderer->render(
                $content,
                $file->getName(),
                $theme,
                $userFolder,
                $documentFolder,
            ),
            Http::STATUS_OK,
            'text/html; charset=utf-8',
            $etag,
        );
    }

    /**
     * @param list<mixed> $nodes
     */
    private function selectSupportedFile(array $nodes): ?File {
        foreach ($nodes as $node) {
            if ($node instanceof File
                && in_array($node->getMimeType(), Application::SUPPORTED_MIMES, true)) {
                return $node;
            }
        }

        return null;
    }

    private function parseFileId(string $fileId): ?int {
        if (!ctype_digit($fileId) || $fileId === '0' || $fileId[0] === '0') {
            return null;
        }
        $max = (string)PHP_INT_MAX;
        if (strlen($fileId) > strlen($max)
            || (strlen($fileId) === strlen($max) && strcmp($fileId, $max) > 0)) {
            return null;
        }

        return (int)$fileId;
    }

    private function errorPage(string $message, int $statusCode): DataDisplayResponse {
        $language = htmlspecialchars($this->l->getLanguageCode(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<!DOCTYPE html><html lang="' . $language . '"><head><meta charset="utf-8">'
            . '<title>' . htmlspecialchars($this->l->t('HTML view'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
            . '<style>body{margin:0;padding:24px;font-family:system-ui,sans-serif;'
            . 'color:#8a2f2f;background:#fff}</style></head><body><p>'
            . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</p></body></html>';

        return $this->page($body, $statusCode, 'text/html; charset=utf-8');
    }

    /**
     * @param string|null $etag null for a page whose bytes depend on more than
     *                          the file itself; it is then not revalidated but
     *                          not stored either
     */
    private function page(string $body, int $statusCode, string $contentType, ?string $etag = null): DataDisplayResponse {
        $response = new DataDisplayResponse($body, $statusCode, ['Content-Type' => $contentType]);
        // The exact EmptyContentSecurityPolicy makes CSPMiddleware leave the
        // response alone; the explicit header then wins in Response::getHeaders().
        $response->setContentSecurityPolicy(new EmptyContentSecurityPolicy());
        $response->addHeader('Content-Security-Policy', SandboxPolicy::header());
        // Without nosniff a document declared as text/html could still be
        // re-interpreted by the browser based on its content.
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        $response->addHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->addHeader('Referrer-Policy', 'no-referrer');
        if ($etag !== null) {
            // no-cache, unlike no-store, lets the browser keep a private copy
            // but revalidate it on every use; the 304 path answers that.
            $response->setETag($etag);
            $response->addHeader('Cache-Control', 'no-cache, private');
        } else {
            $response->addHeader('Cache-Control', 'no-store, private');
        }
        $response->addHeader('Pragma', 'no-cache');
        $response->addHeader('Content-Disposition', 'inline');

        return $response;
    }
}
