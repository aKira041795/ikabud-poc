export type WidgetSourceMode = 'latest' | 'posts' | 'categories';

/** Normalize persisted picker values to unique, positive integer IDs. */
export function normalizeSelectedIds(value: unknown): number[] {
  if (!Array.isArray(value)) {
    return [];
  }

  return Array.from(
    new Set(
      value
        .map((item) => Number(item))
        .filter((item) => Number.isInteger(item) && item > 0),
    ),
  );
}

/** Resolve the source selector, preserving explicit choices over inferred IDs. */
export function deriveWidgetSourceMode(props: Record<string, unknown>): WidgetSourceMode {
  const explicit = String(props.sourceMode || '').trim();
  if (explicit === 'posts' || explicit === 'categories' || explicit === 'latest') {
    return explicit;
  }

  const postIds = normalizeSelectedIds(props.postIds);
  if (postIds.length > 0) {
    return 'posts';
  }

  const categoryIds = normalizeSelectedIds(props.categoryIds);
  if (categoryIds.length > 0) {
    return 'categories';
  }

  return 'latest';
}
