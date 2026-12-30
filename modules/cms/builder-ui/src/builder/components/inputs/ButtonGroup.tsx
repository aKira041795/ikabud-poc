import React from 'react';

export interface ButtonGroupProps {
  label?: string;
  value: string;
  onChange: (value: string) => void;
  options: { value: string; icon: React.ReactNode; title?: string }[];
}

export const ButtonGroup: React.FC<ButtonGroupProps> = ({ label, value, onChange, options }) => (
  <div className="mb-3">
    {label && <label className="block text-[10px] font-medium text-white/40 uppercase tracking-wide mb-1">{label}</label>}
    <div className="flex bg-[#1e1e1e] border border-[#3c3c3c]">
      {options.map(opt => (
        <button
          key={opt.value}
          onClick={() => onChange(opt.value)}
          title={opt.title}
          className={`flex-1 p-1.5 flex items-center justify-center transition-colors ${value === opt.value ? 'bg-[#0078d4] text-white' : 'text-white/50 hover:text-white/80 hover:bg-white/5'
            }`}
        >
          {opt.icon}
        </button>
      ))}
    </div>
  </div>
);
