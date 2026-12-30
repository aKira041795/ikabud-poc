import React, { useEffect, useState } from 'react';

export interface DepartmentSelectorProps {
  value: number[];
  onChange: (value: number[]) => void;
}

export const DepartmentSelector: React.FC<DepartmentSelectorProps> = ({ value, onChange }) => {
  const [departments, setDepartments] = useState<Array<{ id: number; name: string; slug: string }>>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const fetchDepartments = async () => {
      try {
        const response = await fetch('/api/v1/cms/categories?exclude_taxonomy=product', {
          credentials: 'include',
          headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        if ((data.ok || data.success) && Array.isArray(data.data)) {
          setDepartments(data.data);
        }
      } catch (error) {
        console.error('Failed to fetch departments:', error);
      } finally {
        setLoading(false);
      }
    };

    fetchDepartments();
  }, []);

  const handleToggle = (departmentId: number) => {
    if (value.includes(departmentId)) {
      onChange(value.filter(id => id !== departmentId));
    } else {
      onChange([...value, departmentId]);
    }
  };

  if (loading) {
    return <div className="text-xs text-white/60">Loading departments...</div>;
  }

  if (departments.length === 0) {
    return <div className="text-xs text-white/60">No departments found</div>;
  }

  return (
    <div className="space-y-2 max-h-32 overflow-y-auto">
      {departments.map(department => (
        <label key={department.id} className="flex items-center gap-2 text-xs text-white/80 cursor-pointer hover:text-white">
          <input
            type="checkbox"
            checked={value.includes(department.id)}
            onChange={() => handleToggle(department.id)}
            className="w-3 h-3 bg-[#1e1e1e] border border-[#3c3c3c] rounded focus:outline-none focus:border-[#0078d4]"
          />
          <span>{department.name}</span>
        </label>
      ))}
    </div>
  );
};
