import React from 'react';
import { Move } from 'lucide-react';

export interface SpacingControlProps {
  label: string;
  values: { top: string; right: string; bottom: string; left: string };
  onChange: (side: 'top' | 'right' | 'bottom' | 'left', value: string) => void;
  linked?: boolean;
  onLinkChange?: (linked: boolean) => void;
}

export const SpacingControl: React.FC<SpacingControlProps> = ({ label, values, onChange }) => (
  <div className="mb-3">
    <label className="block text-[10px] font-medium text-white/40 uppercase tracking-wide mb-2">{label}</label>
    <div className="grid grid-cols-3 gap-1 items-center">
      <div />
      <input
        type="text"
        value={values.top}
        onChange={(e) => onChange('top', e.target.value)}
        placeholder="0"
        className="w-full px-1 py-1 text-[10px] text-center bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 focus:outline-none focus:border-[#0078d4]"
        title="Top"
      />
      <div />
      <input
        type="text"
        value={values.left}
        onChange={(e) => onChange('left', e.target.value)}
        placeholder="0"
        className="w-full px-1 py-1 text-[10px] text-center bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 focus:outline-none focus:border-[#0078d4]"
        title="Left"
      />
      <div className="w-full h-6 border border-dashed border-white/20 flex items-center justify-center">
        <Move className="w-3 h-3 text-white/30" />
      </div>
      <input
        type="text"
        value={values.right}
        onChange={(e) => onChange('right', e.target.value)}
        placeholder="0"
        className="w-full px-1 py-1 text-[10px] text-center bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 focus:outline-none focus:border-[#0078d4]"
        title="Right"
      />
      <div />
      <input
        type="text"
        value={values.bottom}
        onChange={(e) => onChange('bottom', e.target.value)}
        placeholder="0"
        className="w-full px-1 py-1 text-[10px] text-center bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 focus:outline-none focus:border-[#0078d4]"
        title="Bottom"
      />
      <div />
    </div>
  </div>
);
