<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use SightPress\Core\Page\Entity\Page;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Tenant\Site;

/**
 * The pages of the admin's lists, read a screenful at a time (H-2.9): only the columns a list shows, never the
 * blocks, and never every page of the site. Paging, sorting and filtering happen in the database.
 *
 * Which pages someone may see is worked out in SQL the way the page voter decides it (published pages, and with
 * `page.edit.any` every page, with `page.edit.own` their own pages outside the trash); the screens still ask the
 * authorizer about each row they show. One level of the tree also lists a page someone may not open when pages below
 * it may be, so the way down to them stays.
 */
final readonly class PageRows
{
    /** Rows per screenful of a list. */
    public const int PER_PAGE = 50;

    /** Most pages offered as a place to put a page. */
    public const int CHOICES = 20;

    /** Title order or newest change first, for lists of pages that match filters. */
    public const string BY_TITLE = 'title';
    public const string BY_CHANGE = 'changed';

    private const array COLUMNS = ['p.id', 'p.parent_id', 'p.tree_path', 'p.depth', 'p.state', 'p.is_public', 'p.author_id', 'p.updated_at', 'p.publish_at', 'p.unpublish_at'];

    public function __construct(
        private Connection $connection,
        private Site $site,
    ) {
    }

    /**
     * The pages right under a page (or at the top level) the person may see, or that have such pages below them, in
     * the site's order.
     *
     * @return list<PageRow>
     */
    public function level(Actor $actor, ?int $under, int $offset, int $limit = self::PER_PAGE): array
    {
        $query = $this->levelQuery($actor, $under)->select(...self::COLUMNS)
            ->orderBy('p.sort_order', 'ASC')->addOrderBy('p.id', 'ASC')
            ->setFirstResult(max(0, $offset))->setMaxResults($limit);

        return $this->read($query);
    }

    /**
     * How many pages {@see level()} lists in all.
     */
    public function countLevel(Actor $actor, ?int $under): int
    {
        return $this->count($this->levelQuery($actor, $under)->select('COUNT(*)'));
    }

    /**
     * How many pages {@see level()} would list under each of these pages; pages with none are left out.
     *
     * @param list<int> $ids
     *
     * @return array<int, int> page id => count
     */
    public function childCounts(Actor $actor, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->connection->createQueryBuilder()
            ->select('p.parent_id', 'COUNT(*)')
            ->from('pages', 'p')
            ->where('p.parent_id IN (:parents)')
            ->setParameter('parents', $ids, ArrayParameterType::INTEGER)
            ->groupBy('p.parent_id');
        $listed = $this->listed($query, $actor);
        if ($listed !== null) {
            $query->andWhere($listed);
        }
        $counts = [];
        foreach ($query->executeQuery()->fetchAllNumeric() as [$parent, $count]) {
            $counts[self::integer($parent)] = self::integer($count);
        }

        return $counts;
    }

    /**
     * The pages the person may see that match the filter, sorted as it says.
     *
     * @return list<PageRow>
     */
    public function matching(Actor $actor, PageFilter $filter, int $offset, int $limit = self::PER_PAGE): array
    {
        $query = $this->filtered($actor, $filter)->select(...self::COLUMNS)->setFirstResult(max(0, $offset))->setMaxResults($limit);
        if ($filter->sort === self::BY_CHANGE) {
            $query->orderBy('p.updated_at', 'DESC')->addOrderBy('p.id', 'DESC');
        } else {
            $query->leftJoin('p', 'page_translations', 'd', 'd.page_id = p.id AND d.locale = :default')
                ->setParameter('default', $this->site->defaultLocale)
                ->orderBy("COALESCE(LOWER(d.title), '')", 'ASC')->addOrderBy('p.id', 'ASC');
        }

        return $this->read($query);
    }

    /**
     * How many pages {@see matching()} finds in all.
     */
    public function countMatching(Actor $actor, PageFilter $filter): int
    {
        return $this->count($this->filtered($actor, $filter)->select('COUNT(*)'));
    }

    /**
     * Some pages by id, whoever may see them (the screens decide what to show of them).
     *
     * @param list<int> $ids
     *
     * @return array<int, PageRow> by id
     */
    public function rows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = [];
        $query = $this->connection->createQueryBuilder()->select(...self::COLUMNS)->from('pages', 'p')
            ->where('p.id IN (:ids)')->setParameter('ids', array_values(array_unique($ids)), ArrayParameterType::INTEGER);
        foreach ($this->read($query) as $row) {
            $rows[$row->id] = $row;
        }

        return $rows;
    }

    /**
     * Pages a page can be put under, for a person who may see them: not in the trash, with room for one more level
     * below, and never the page being moved or a page under it. With text, up to {@see CHOICES} pages with it in a
     * title (in any language), by title; without, the top-level pages in the site's order.
     *
     * @return list<PageRow>
     */
    public function parentChoices(Actor $actor, string $text, ?Page $moving = null, int $limit = self::CHOICES): array
    {
        $query = $this->placesFor($actor, $moving)->setMaxResults($limit);
        $text = trim($text);
        if ($text === '') {
            $query->andWhere('p.parent_id IS NULL')->orderBy('p.sort_order', 'ASC')->addOrderBy('p.id', 'ASC');
        } else {
            $this->titleContains($query, $text);
            $query->leftJoin('p', 'page_translations', 'd', 'd.page_id = p.id AND d.locale = :default')
                ->setParameter('default', $this->site->defaultLocale)
                ->orderBy("COALESCE(LOWER(d.title), '')", 'ASC')->addOrderBy('p.id', 'ASC');
        }

        return $this->read($query);
    }

    /**
     * The page with this id when it is one of the places {@see parentChoices()} could offer, else null.
     */
    public function parentChoice(Actor $actor, int $id, ?Page $moving = null): ?PageRow
    {
        $query = $this->placesFor($actor, $moving)->andWhere('p.id = :choice')->setParameter('choice', $id, ParameterType::INTEGER);

        return $this->read($query)[0] ?? null;
    }

    private function placesFor(Actor $actor, ?Page $moving): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->select(...self::COLUMNS)->from('pages', 'p')
            ->where('p.state <> :trash', 'p.depth < :depth')
            ->setParameter('trash', PageState::Trash->value)
            ->setParameter('depth', Page::MAX_DEPTH - 1, ParameterType::INTEGER);
        $visible = $this->visible($query, $actor, 'p');
        if ($visible !== null) {
            $query->andWhere($visible);
        }
        if ($moving !== null) {
            $query->andWhere('p.id <> :moving', 'p.tree_path NOT LIKE :below')
                ->setParameter('moving', (int) $moving->id(), ParameterType::INTEGER)
                ->setParameter('below', $moving->treePath() . '%');
        }

        return $query;
    }

    private function levelQuery(Actor $actor, ?int $under): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->from('pages', 'p');
        if ($under === null) {
            $query->where('p.parent_id IS NULL');
        } else {
            $query->where('p.parent_id = :under')->setParameter('under', $under, ParameterType::INTEGER);
        }
        $listed = $this->listed($query, $actor);
        if ($listed !== null) {
            $query->andWhere($listed);
        }

        return $query;
    }

    private function filtered(Actor $actor, PageFilter $filter): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->from('pages', 'p')->where('1 = 1');
        $visible = $this->visible($query, $actor, 'p');
        if ($visible !== null) {
            $query->andWhere($visible);
        }
        if ($filter->state !== null) {
            $query->andWhere('p.state = :state')->setParameter('state', $filter->state->value);
        }
        if ($filter->text !== '') {
            $this->titleContains($query, $filter->text);
        }
        if ($filter->mine) {
            $query->andWhere('p.author_id = :mine')->setParameter('mine', $actor->userId ?? 0, ParameterType::INTEGER);
        }

        return $query;
    }

    /**
     * A title of the page, in any language, has the text in it (ignoring case).
     */
    private function titleContains(QueryBuilder $query, string $text): void
    {
        $query->andWhere("EXISTS (SELECT 1 FROM page_translations x WHERE x.page_id = p.id AND LOWER(x.title) LIKE :text ESCAPE '!')")
            ->setParameter('text', '%' . $this->connection->getDatabasePlatform()->escapeStringForLike(mb_strtolower($text), '!') . '%');
    }

    /**
     * Pages a level of the tree lists: those the person may see, and those with such a page anywhere below them.
     * Null when they may see every page.
     */
    private function listed(QueryBuilder $query, Actor $actor): ?string
    {
        $visible = $this->visible($query, $actor, 'p');
        if ($visible === null) {
            return null;
        }
        $below = $this->connection->getDatabasePlatform()->getConcatExpression('p.tree_path', "'%'");

        return sprintf('(%s OR EXISTS (SELECT 1 FROM pages b WHERE b.tree_path LIKE %s AND b.id <> p.id AND %s))', $visible, $below, (string) $this->visible($query, $actor, 'b'));
    }

    /**
     * The page voter's "view" in SQL ({@see \SightPress\Core\Rbac\PageVoter}); null when every page may be seen.
     */
    private function visible(QueryBuilder $query, Actor $actor, string $alias): ?string
    {
        if ($actor->has('page.edit.any')) {
            return null;
        }
        $query->setParameter('published', PageState::Published->value);
        $published = sprintf('%s.state = :published', $alias);
        if (!$actor->isSignedIn()) {
            $query->setParameter('public', true, ParameterType::BOOLEAN);
            $published .= sprintf(' AND %s.is_public = :public', $alias);
        }
        $sql = '(' . $published . ')';
        if ($actor->has('page.edit.own') && $actor->userId !== null) {
            $query->setParameter('trash', PageState::Trash->value)->setParameter('me', $actor->userId, ParameterType::INTEGER);
            $sql .= sprintf(' OR (%1$s.state <> :trash AND %1$s.author_id = :me)', $alias);
        }

        return '(' . $sql . ')';
    }

    /**
     * The rows a query finds, with the titles and addresses of their translations (one more query).
     *
     * @return list<PageRow>
     */
    private function read(QueryBuilder $query): array
    {
        $found = $query->executeQuery()->fetchAllNumeric();
        if ($found === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => self::integer($row[0]), $found);
        $translations = [];
        $rows = $this->connection->createQueryBuilder()
            ->select('page_id', 'locale', 'title', 'url_path', 'machine_drafted')
            ->from('page_translations')
            ->where('page_id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->executeQuery()->fetchAllNumeric();
        foreach ($rows as [$page, $locale, $title, $path, $machine]) {
            $translations[self::integer($page)][self::text($locale)] = ['title' => self::text($title), 'path' => self::text($path), 'machine' => $this->flag($machine)];
        }

        return array_map(function (array $row) use ($translations): PageRow {
            [$id, $parent, $treePath, $depth, $state, $public, $author, $updated, $publish, $unpublish] = $row;
            $own = $translations[self::integer($id)] ?? [];
            ksort($own);

            return new PageRow(
                self::integer($id),
                $parent === null ? null : self::integer($parent),
                self::text($treePath),
                self::integer($depth),
                PageState::tryFrom(self::text($state)) ?? PageState::Draft,
                $this->flag($public),
                $author === null ? null : self::integer($author),
                $this->time($updated) ?? new DateTimeImmutable('@0'),
                $this->time($publish),
                $this->time($unpublish),
                $own,
            );
        }, $found);
    }

    private function count(QueryBuilder $query): int
    {
        return self::integer($query->executeQuery()->fetchOne());
    }

    private function flag(mixed $value): bool
    {
        return (bool) $this->connection->convertToPHPValue($value, Types::BOOLEAN);
    }

    private function time(mixed $value): ?DateTimeImmutable
    {
        $time = $value === null ? null : $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $time instanceof DateTimeImmutable ? $time : null;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
