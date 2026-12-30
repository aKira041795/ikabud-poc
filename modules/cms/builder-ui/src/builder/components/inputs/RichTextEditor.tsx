import React, { useRef } from 'react';
import { Editor } from '@tinymce/tinymce-react';

export interface RichTextEditorProps {
  label?: string;
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
}

export const RichTextEditor: React.FC<RichTextEditorProps> = ({ label, value, onChange, placeholder }) => {
  const editorRef = useRef<any>(null);

  return (
    <div className="mb-3">
      {label && <label className="block text-[10px] font-medium text-white/40 uppercase tracking-wide mb-1">{label}</label>}
      <div className="border border-[#3c3c3c] rounded overflow-hidden" style={{ minHeight: '200px' }}>
        <Editor
          tinymceScriptSrc="/assets/cms/tinymce/tinymce.min.js"
          licenseKey="gpl"
          onInit={(_evt, editor) => {
            editorRef.current = editor;
          }}
          value={value || ''}
          onEditorChange={(newValue) => onChange(newValue)}
          init={{
            height: 250,
            menubar: false,
            statusbar: false,
            placeholder: placeholder || 'Enter text...',
            skin: 'oxide-dark',
            content_css: 'dark',

            // Toolbar with formatting options
            toolbar: 'blocks | bold italic underline | alignleft aligncenter alignright | bullist numlist | link | removeformat',

            // Required plugins
            plugins: ['link', 'lists'],

            // Block formats
            block_formats: 'Paragraph=p; Heading 2=h2; Heading 3=h3; Heading 4=h4',

            // Content styling for dark theme
            content_style: `
              body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                font-size: 14px;
                line-height: 1.6;
                color: #e0e0e0;
                background-color: #1e1e1e;
                margin: 8px;
                padding: 0;
              }
              p { margin: 0 0 0.75em 0; }
              ul, ol { margin: 0.5em 0; padding-left: 1.5em; }
              li { margin: 0.25em 0; }
              h2, h3, h4 { margin: 0.5em 0; color: #fff; }
              a { color: #0078d4; }
            `,
          }}
        />
      </div>
    </div>
  );
};
