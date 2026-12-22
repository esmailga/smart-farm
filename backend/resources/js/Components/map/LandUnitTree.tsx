import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { LandUnit, TreeNode } from '../../types/farm';

interface Props {
    tree: TreeNode[];
    units: Record<string, LandUnit>;
    selectedId: string | null;
    onSelect: (id: string) => void;
}

/** Farm > Field > Block > Row picker: choosing a unit zooms the map to it. */
export default function LandUnitTree({ tree, units, selectedId, onSelect }: Props) {
    const { t } = useTranslation();

    if (tree.length === 0) {
        return <p className="px-3 py-4 text-sm text-stone-500">{t('map.tree_empty')}</p>;
    }

    return (
        <ul role="tree" aria-label={t('map.areas')} className="py-1 text-sm">
            {tree.map((node) => (
                <TreeItem key={node.id} node={node} units={units} selectedId={selectedId} onSelect={onSelect} depth={0} />
            ))}
        </ul>
    );
}

function TreeItem({ node, units, selectedId, onSelect, depth }: { node: TreeNode; units: Record<string, LandUnit>; selectedId: string | null; onSelect: (id: string) => void; depth: number }) {
    const { t, locale } = useTranslation();
    // Rows are many: keep their parent folded until opened.
    const [open, setOpen] = useState(depth < 1 && !node.children.every((c) => units[c.id]?.type === 'row'));
    const unit = units[node.id];
    if (!unit) return null;
    const hasChildren = node.children.length > 0;

    return (
        <li role="treeitem" aria-expanded={hasChildren ? open : undefined} aria-selected={selectedId === unit.id}>
            <div className={`flex items-center gap-1 pe-2 md:py-1 ${selectedId === unit.id ? 'bg-green-50' : 'hover:bg-stone-50'}`} style={{ paddingInlineStart: `${depth * 14 + 6}px` }}>
                <button
                    type="button"
                    onClick={() => setOpen(!open)}
                    className={`flex h-11 w-9 shrink-0 items-center justify-center text-stone-500 md:h-6 md:w-5 ${hasChildren ? '' : 'invisible'}`}
                    aria-label={open ? t('map.collapse') : t('map.expand')}
                >
                    <span className={`inline-block transition-transform ${open ? 'rotate-90 rtl:-rotate-90' : ''}`}>›</span>
                </button>
                <span className="h-3 w-3 shrink-0 rounded-sm" style={{ backgroundColor: unit.color }} />
                <button type="button" onClick={() => onSelect(unit.id)} className="min-h-11 min-w-0 flex-1 truncate text-start md:min-h-6">
                    {unit.name}
                    <span className="ms-1 text-xs text-stone-500">· {unit.type_label}</span>
                </button>
                {unit.plants > 0 && <span className="shrink-0 text-xs text-stone-500">{formatNumber(unit.plants, locale)}</span>}
                {!unit.has_geometry && (
                    <span className="shrink-0 text-xs text-amber-600" title={t('map.no_shape')}>
                        ◌
                    </span>
                )}
            </div>
            {hasChildren && open && (
                <ul role="group">
                    {node.children.map((child) => (
                        <TreeItem key={child.id} node={child} units={units} selectedId={selectedId} onSelect={onSelect} depth={depth + 1} />
                    ))}
                </ul>
            )}
        </li>
    );
}
