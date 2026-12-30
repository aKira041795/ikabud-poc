import React, { useEffect, useState } from 'react';

export interface MenuSelectorProps {
  value: number;
  onChange: (value: number) => void;
}

export const MenuSelector: React.FC<MenuSelectorProps> = ({ value, onChange }) => {
  const [menus, setMenus] = useState<Array<{ id: number; name: string; location: string | null; item_count: number }>>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const fetchMenus = async () => {
      try {
        const response = await fetch('/api/v1/cms/menus', {
          credentials: 'include',
          headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        if (Array.isArray(data.menus)) {
          setMenus(data.menus);
        } else if (Array.isArray(data.data)) {
          setMenus(data.data);
        }
      } catch (error) {
        console.error('Failed to fetch menus:', error);
      } finally {
        setLoading(false);
      }
    };
    fetchMenus();
  }, []);

  if (loading) return <div className="text-xs text-white/60 py-1">Loading menus…</div>;
  if (menus.length === 0) return <div className="text-xs text-white/50 py-1">No menus found. Create one in CMS → Menus.</div>;

  return (
    <select
      value={value || 0}
      onChange={(e) => onChange(Number(e.target.value))}
      className="w-full px-2 py-1.5 text-xs bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 focus:outline-none focus:border-[#0078d4] rounded"
    >
      <option value={0}>— Select a menu —</option>
      {menus.map((menu) => (
        <option key={menu.id} value={menu.id}>
          {menu.name}{menu.location ? ` (${menu.location})` : ''} · {menu.item_count} items
        </option>
      ))}
    </select>
  );
};
