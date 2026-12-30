import React from 'react';

export interface InputProps {
  label?: string;
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
  type?: 'text' | 'number' | 'color' | 'url';
  className?: string;
}

export const TextInput: React.FC<InputProps> = ({ label, value, onChange, placeholder, type = 'text', className = '' }) => (
  <div className={`mb-3 ${className}`}>
    {label && <label className="block text-[10px] font-medium text-white/40 uppercase tracking-wide mb-1">{label}</label>}
    <input
      type={type}
      value={value || ''}
      onChange={(e) => onChange(e.target.value)}
      placeholder={placeholder}
      className="w-full px-2 py-1.5 text-xs bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 placeholder-white/30 focus:outline-none focus:border-[#0078d4]"
    />
  </div>
);
