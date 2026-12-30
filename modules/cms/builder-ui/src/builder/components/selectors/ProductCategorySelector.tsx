import React, { useEffect, useState } from 'react';

export interface ProductCategorySelectorProps {
  value: number[];
  onChange: (value: number[]) => void;
}

export const ProductCategorySelector: React.FC<ProductCategorySelectorProps> = ({ value, onChange }) => {
  const [categories, setCategories] = useState<Array<{ id: number; name: string; slug: string }>>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const fetchCategories = async () => {
      try {
        const response = await fetch('/api/v1/ecommerce/categories', {
          credentials: 'include',
          headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        const nextCategories = Array.isArray(data.categories)
          ? data.categories
          : Array.isArray(data.data?.categories)
            ? data.data.categories
            : Array.isArray(data.data)
              ? data.data
              : [];

        if ((data.ok || data.success) && nextCategories.length > 0) {
          setCategories(nextCategories);
        }
      } catch (error) {
        console.error('Failed to fetch product categories:', error);
      } finally {
        setLoading(false);
      }
    };

    fetchCategories();
  }, []);

  const handleToggle = (categoryId: number) => {
    if (value.includes(categoryId)) {
      onChange(value.filter(id => id !== categoryId));
    } else {
      onChange([...value, categoryId]);
    }
  };

  if (loading) {
    return <div className="text-xs text-white/60">Loading categories...</div>;
  }

  if (categories.length === 0) {
    return <div className="text-xs text-white/60">No categories yet — all products will show.</div>;
  }

  return (
    <div className="space-y-2 max-h-32 overflow-y-auto">
      {categories.map(category => (
        <label key={category.id} className="flex items-center gap-2 text-xs text-white/80 cursor-pointer hover:text-white">
          <input
            type="checkbox"
            checked={value.includes(category.id)}
            onChange={() => handleToggle(category.id)}
            className="w-3 h-3 bg-[#1e1e1e] border border-[#3c3c3c] rounded focus:outline-none focus:border-[#0078d4]"
          />
          <span>{category.name}</span>
        </label>
      ))}
    </div>
  );
};
