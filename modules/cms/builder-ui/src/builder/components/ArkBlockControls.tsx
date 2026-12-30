/**
 * ArkBlockControls — the inspector for blocks that have no bespoke panel.
 *
 * WHY: four ARK blocks the builder offers (hero, stat_row, price_display,
 * progress_bar) are named nowhere in PropertiesPanel, so an author could insert
 * them and could never edit their content. ARK already carries a `controls`
 * definition for every governed block; this renders that schema so a block is
 * editable the moment it is governed, with no bespoke code.
 *
 * The definition is fetched per block type on demand. The same data in the boot
 * payload cost 25,662 bytes on every boot for readers that never ran, so it is
 * not pushed — this asks for one type, once, when the author selects it.
 *
 * INVARIANT: a control key must be a real prop (`defaultProps`/`defaultStyle`).
 * Enforced server-side by tests/ark_control_parity_test.php — a control for a key
 * that does not exist writes data nothing renders, which looks editable and does
 * nothing. That is why this component adds no fallback keys of its own.
 */

import React, { memo, useEffect, useState } from 'react';
import { cmsApi } from '../../lib/api';

interface ArkControlSpec {
  type?: string;
  label?: string;
  default?: unknown;
  options?: unknown[];
}

interface ArkBlockDefinitionLike {
  type: string;
  label: string;
  category?: string;
  controls?: Record<string, ArkControlSpec>;
}

interface ArkBlockControlsProps {
  nodeType: string;
  props: Record<string, unknown>;
  onChange: (key: string, value: unknown) => void;
}

// One fetch per block type per session; the definition is static on disk.
const definitionCache = new Map<string, ArkBlockDefinitionLike | null>();

const fieldClass =
  'w-full bg-[#1e1e1e] border border-[#3c3c3c] rounded px-2 py-1 text-xs text-white/90 focus:outline-none focus:border-blue-500';

function labelFor(key: string, spec: ArkControlSpec): string {
  if (spec.label) {
    return spec.label;
  }
  return key
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/[_-]/g, ' ')
    .replace(/^\w/, (c) => c.toUpperCase());
}

const ArkBlockControls: React.FC<ArkBlockControlsProps> = ({ nodeType, props, onChange }) => {
  const [definition, setDefinition] = useState<ArkBlockDefinitionLike | null>(
    () => definitionCache.get(nodeType) ?? null
  );
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let cancelled = false;
    if (definitionCache.has(nodeType)) {
      setDefinition(definitionCache.get(nodeType) ?? null);
      return () => {
        cancelled = true;
      };
    }
    setDefinition(null);
    setFailed(false);
    cmsApi
      .getBlockDefinition(nodeType)
      .then((response) => (response.ok ? response.json() : null))
      .then((payload) => {
        const block: ArkBlockDefinitionLike | null =
          payload && payload.ok && payload.block ? payload.block : null;
        definitionCache.set(nodeType, block);
        if (!cancelled) {
          setDefinition(block);
        }
      })
      .catch(() => {
        if (!cancelled) {
          setFailed(true);
        }
      });
    return () => {
      cancelled = true;
    };
  }, [nodeType]);

  if (failed || !definition || !definition.controls) {
    return null;
  }

  const entries = Object.entries(definition.controls);
  if (entries.length === 0) {
    return null;
  }

  return (
    <div className="border-b border-[#3c3c3c] pb-3 mb-3">
      <div className="flex items-center gap-1.5 px-1 pb-2">
        <span className="text-[11px] font-semibold text-white/70">
          {definition.label || nodeType}
        </span>
        <span className="text-[10px] text-white/30">ARK</span>
      </div>
      <div className="space-y-2 px-1">
        {entries.map(([key, spec]) => {
          const kind = spec.type || 'text';
          const value = props[key] !== undefined ? props[key] : spec.default;
          const inputId = `ark-control-${nodeType}-${key}`;

          if (kind === 'toggle') {
            return (
              <label key={key} htmlFor={inputId} className="flex items-center gap-2 text-xs text-white/70">
                <input
                  id={inputId}
                  type="checkbox"
                  checked={Boolean(value)}
                  onChange={(event) => onChange(key, event.target.checked)}
                />
                <span>{labelFor(key, spec)}</span>
              </label>
            );
          }

          if (kind === 'number') {
            return (
              <div key={key}>
                <label htmlFor={inputId} className="block text-[11px] text-white/50 mb-1">
                  {labelFor(key, spec)}
                </label>
                <input
                  id={inputId}
                  type="number"
                  className={fieldClass}
                  value={value === undefined || value === null ? '' : String(value)}
                  onChange={(event) => {
                    const raw = event.target.value;
                    onChange(key, raw === '' ? undefined : Number(raw));
                  }}
                />
              </div>
            );
          }

          if (kind === 'json') {
            const text = value === undefined ? '' : JSON.stringify(value, null, 2);
            return (
              <div key={key}>
                <label htmlFor={inputId} className="block text-[11px] text-white/50 mb-1">
                  {labelFor(key, spec)}
                </label>
                <textarea
                  id={inputId}
                  rows={3}
                  className={fieldClass}
                  defaultValue={text}
                  onChange={(event) => {
                    try {
                      onChange(key, JSON.parse(event.target.value));
                    } catch {
                      // Keep the last valid value; the author is still typing.
                    }
                  }}
                />
              </div>
            );
          }

          return (
            <div key={key}>
              <label htmlFor={inputId} className="block text-[11px] text-white/50 mb-1">
                {labelFor(key, spec)}
              </label>
              <input
                id={inputId}
                type="text"
                className={fieldClass}
                value={value === undefined || value === null ? '' : String(value)}
                onChange={(event) => onChange(key, event.target.value)}
              />
            </div>
          );
        })}
      </div>
    </div>
  );
};

export default memo(ArkBlockControls);
