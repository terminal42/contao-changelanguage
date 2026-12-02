<?php

declare(strict_types=1);

namespace Terminal42\ChangeLanguage\EventListener\DataContainer;

use Composer\InstalledVersions;
use Contao\Backend;
use Contao\BackendUser;
use Contao\Config;
use Contao\CoreBundle\DataContainer\RecordLabel;
use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\Date;
use Contao\StringUtil;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Terminal42\ChangeLanguage\Helper\LabelCallback;

#[AsHook('loadDataContainer')]
class MissingLanguageIconListener implements ResetInterface
{
    /**
     * @var array<int|string, array<int|string>>|null
     */
    private array|null $pageCache = null;

    /**
     * @var array<string, array<int, int>>|null
     */
    private array|null $translationCache = null;

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Connection $connection,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * Override core labels to show missing language information.
     */
    public function __invoke(string $table): void
    {
        switch ($table) {
            case 'tl_page':
                LabelCallback::createAndRegister($table, $this->onPageLabel(...));
                break;

            case 'tl_article':
                LabelCallback::createAndRegister($table, $this->onArticleLabel(...));
                break;

            case 'tl_news':
                if (InstalledVersions::isInstalled('contao/news-bundle')) {
                    LabelCallback::createAndRegister($table, $this->onNewsLabel(...));
                }
                break;

            case 'tl_calendar_events':
                if (InstalledVersions::isInstalled('contao/calendar-bundle')) {
                    LabelCallback::createAndRegister($table, $this->onCalendarEventLabel(...));
                }
                break;

            case 'tl_faq':
                if (InstalledVersions::isInstalled('contao/faq-bundle')) {
                    LabelCallback::createAndRegister($table, $this->onFaqLabel(...));
                }
                break;
        }
    }

    public function reset(): void
    {
        $this->pageCache = null;
        $this->translationCache = null;
    }

    /**
     * Adds missing translation warning to page tree.
     *
     * @param array{0: array<string, int|string>, 1: string} $args
     */
    private function onPageLabel(array $args, mixed $previousResult = null): RecordLabel|string
    {
        [$row, $label] = $args;

        if ($previousResult) {
            $label = $previousResult;
        }

        if (
            'root' === $row['type']
            || 'folder' === $row['type']
            || 'page' !== $this->requestStack->getCurrentRequest()?->query->get('do')
            || !$this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_page::languageMain')
        ) {
            return $label;
        }

        $translation = $this->getPageTranslation((int) $row['id']);
        $languageMain = $translation['languageMain'] ?? null;

        if (null !== $languageMain && 0 === (int) $languageMain) {
            return $this->generateLabelWithWarning($label);
        }

        $token = $this->tokenStorage->getToken();
        $user = $token ? $token->getUser() : null;

        if (
            ($translation['languageMain'] ?? null) > 0
            && $user instanceof BackendUser
            && \is_array($user->pageLanguageLabels)
            && \in_array($translation['rootId'] ?? null, $user->pageLanguageLabels, false)
        ) {
            return $this->appendHtml($label, \sprintf(
                ' <span style="color:#999;padding-left:3px">(<a href="%s" title="%s" style="color:#999">%s</a>)</span>',
                Backend::addToUrl('pn='.$translation['languageMain']),
                StringUtil::specialchars($GLOBALS['TL_LANG']['MSC']['selectNode']),
                $translation['mainTitle'] ?? '',
            ));
        }

        return $label;
    }

    /**
     * Adds missing translation warning to article tree.
     *
     * @param array{0: array<string, int|string>, 1: string} $args
     */
    private function onArticleLabel(array $args, mixed $previousResult = null): RecordLabel|string
    {
        [$row, $label] = $args;

        if ($previousResult) {
            $label = $previousResult;
        }

        if (
            !$row['showTeaser']
            || !$this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_article::languageMain')
        ) {
            return $label;
        }

        if (0 === $this->getChildTranslation((int) $row['id'], 'tl_article', 'tl_page', 'languageMain')) {
            return $this->generateLabelWithWarning($label);
        }

        return $label;
    }

    /**
     * Generate missing translation warning for news child records.
     *
     * @param array{0: array<string, int|string>} $args
     */
    private function onNewsLabel(array $args, mixed $previousResult = null): mixed
    {
        $row = $args[0];
        $label = $previousResult;

        if (empty($label)) {
            $date = Date::parse(Config::get('datimFormat'), $row['date']);

            // Contao 6 escapes plain strings returned by label callbacks
            $label = class_exists(RecordLabel::class)
                ? RecordLabel::fromHtml($row['headline'].' <span class="label-info">['.StringUtil::specialchars($date).']</span>')
                : '<div class="tl_content_left">'.$row['headline'].' <span style="color:#999;padding-left:3px">['.$date.']</span></div>';
        }

        if (!$this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_news::languageMain')) {
            return $label;
        }

        if (0 === $this->getChildTranslation((int) $row['id'], 'tl_news', 'tl_news_archive', 'master')) {
            if ($label instanceof RecordLabel) {
                return $this->generateLabelWithWarning($label);
            }

            // Before Contao 5.7
            if (!\is_array($label)) {
                return preg_replace(
                    '#</div>#',
                    $this->generateLabelWithWarning('').'</div>',
                    (string) $label,
                    1,
                );
            }

            $label[0] = $this->generateLabelWithWarning($label[0]);
        }

        return $label;
    }

    /**
     * Generate missing translation warning for calendar events child records.
     *
     * @param array{0: array<string, int|string>} $args
     */
    private function onCalendarEventLabel(array $args, mixed $previousResult = null): RecordLabel|string
    {
        $row = $args[0];
        $label = $previousResult instanceof RecordLabel ? $previousResult : (string) $previousResult;

        if (!$this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_calendar_events::languageMain')) {
            return $label;
        }

        if (0 === $this->getChildTranslation((int) $row['id'], 'tl_calendar_events', 'tl_calendar', 'master')) {
            if (\is_string($label) && str_contains($label, '</div>')) {
                return preg_replace(
                    '#</div>#',
                    $this->generateLabelWithWarning('', 'position:absolute;top:6px').'</div>',
                    $label,
                    1,
                );
            }

            return $this->generateLabelWithWarning($label);
        }

        return $label;
    }

    /**
     * Generate missing translation warning for faq child records.
     *
     * @param array{0: array<string, int|string>} $args
     */
    private function onFaqLabel(array $args, mixed $previousResult = null): mixed
    {
        $row = $args[0];
        $label = $previousResult;

        if (!$this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_faq::languageMain')) {
            return $label;
        }

        if (0 === $this->getChildTranslation((int) $row['id'], 'tl_faq', 'tl_faq_category', 'master')) {
            if ($label instanceof RecordLabel) {
                return $this->generateLabelWithWarning($label);
            }

            // Before Contao 5.7
            if (!\is_array($label)) {
                return preg_replace(
                    '#</div>#',
                    $this->generateLabelWithWarning('').'</div>',
                    (string) $label,
                    1,
                );
            }

            $label[0] = $this->generateLabelWithWarning($label[0]);
        }

        return $label;
    }

    private function generateLabelWithWarning(RecordLabel|string $label, string $imgStyle = ''): RecordLabel|string
    {
        return $this->appendHtml($label, \sprintf(
            '<span style="padding-left:3px"><img src="%s" alt="%s" title="%s" style="%s"></span>',
            'bundles/terminal42changelanguage/language-warning.svg',
            $GLOBALS['TL_LANG']['MSC']['noMainLanguage'],
            $GLOBALS['TL_LANG']['MSC']['noMainLanguage'],
            $imgStyle,
        ));
    }

    /**
     * Appends markup to a label. Casting a RecordLabel to string would get the markup escaped again.
     */
    private function appendHtml(RecordLabel|string $label, string $html): RecordLabel|string
    {
        if ($label instanceof RecordLabel) {
            $label->htmlLabel = ($label->htmlLabel ?? StringUtil::specialchars($label->label)).$html;

            return $label;
        }

        return $label.$html;
    }

    /**
     * @return array{languageMain: int, mainTitle: string|null}|null
     */
    private function getPageTranslation(int $id): array|null
    {
        if (null !== $this->pageCache) {
            return $this->pageCache[$id] ?? null;
        }

        $childRecords = function (array $parentIds, int $rootId, $return = []) use (&$childRecords) {
            $children = $this->connection->fetchAllAssociativeIndexed(
                <<<SQL
                        SELECT
                            c.id,
                            IFNULL(t.id, 0) AS languageMain,
                            t.title AS mainTitle,
                            $rootId as rootId
                        FROM tl_page c
                            LEFT JOIN tl_page t ON c.languageMain=t.id
                        WHERE c.pid IN(?)
                    SQL,
                [array_keys($parentIds)],
                [ArrayParameterType::INTEGER],
            );

            if ($children) {
                $return = $children + $childRecords($children, $rootId, $return);
            }

            return $return;
        };

        $this->pageCache = [];

        $rootIds = $this->connection->fetchFirstColumn("SELECT id FROM tl_page WHERE type='root' AND (fallback='' OR languageRoot>0)");
        $rootIds = array_map(intval(...), $rootIds);

        foreach ($rootIds as $rootId) {
            $this->pageCache += $childRecords([$rootId => []], $rootId);
        }

        return $this->pageCache[$id] ?? null;
    }

    private function getChildTranslation(int $id, string $table, string $ptable, string $parentField): int|null
    {
        if (isset($this->translationCache[$table])) {
            return $this->translationCache[$table][$id] ?? null;
        }

        $this->translationCache[$table] = array_map(
            intval(...),
            $this->connection->fetchAllKeyValue(
                <<<SQL
                        SELECT
                            c.id,
                            IFNULL(ct.id, 0)
                        FROM $table c
                            JOIN $ptable p ON c.pid=p.id
                            LEFT JOIN $table ct ON c.languageMain=ct.id
                            LEFT JOIN $ptable pt ON p.$parentField=pt.id
                        WHERE pt.id > 0
                    SQL,
            ),
        );

        return $this->translationCache[$table][$id] ?? null;
    }
}
