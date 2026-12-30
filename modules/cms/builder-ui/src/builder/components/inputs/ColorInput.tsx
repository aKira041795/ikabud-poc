import React from 'react';
import type { InputProps } from './TextInput';

export interface ColorInputProps extends InputProps {}

export const ColorInput: React.FC<ColorInputProps> = ({ label, value, onChange, placeholder }) => (
  <div className="mb-3">
    {label && <label className="block text-[10px] font-medium text-white/40 uppercase tracking-wide mb-1">{label}</label>}
    <div className="flex gap-2">
      <input
        type="color"
        value={value || '#000000'}
        onChange={(e) => onChange(e.target.value)}
        className="w-8 h-8 bg-transparent border border-[#3c3c3c] cursor-pointer"
      />
      <input
        type="text"
        value={value || ''}
        onChange={(e) => onChange(e.target.value)}
        placeholder={placeholder || '#000000'}
        className="flex-1 px-2 py-1.5 text-xs bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 placeholder-white/30 focus:outline-none focus:border-[#0078d4]"
      />
    </div>
  </div>
);
