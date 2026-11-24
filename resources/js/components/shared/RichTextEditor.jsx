import React, { useEffect } from 'react';
import { useEditor, EditorContent } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import TextAlign from '@tiptap/extension-text-align';
import Placeholder from '@tiptap/extension-placeholder';
import {
    Bold, Italic, Underline, Strikethrough,
    List, ListOrdered, Heading1, Heading2, Heading3,
    AlignLeft, AlignCenter, AlignRight, AlignJustify,
    Undo2, Redo2, Quote, Minus, RemoveFormatting,
} from 'lucide-react';
import { useT } from './LocaleProvider';

const toolbarBtn = (active, disabled) => `
    p-1.5 rounded transition
    ${disabled ? 'text-gray-300 dark:text-slate-700 cursor-not-allowed' : 'text-gray-600 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-700'}
    ${active && !disabled ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300' : ''}
`;

function ToolbarButton({ icon: Icon, onClick, isActive, disabled, title }) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            className={toolbarBtn(isActive, disabled)}
            title={title}
        >
            <Icon className="w-4 h-4" />
        </button>
    );
}

function Divider() {
    return <div className="w-px h-6 bg-gray-200 dark:bg-slate-700 mx-0.5" />;
}

export default function RichTextEditor({ value, onChange, onEditorReady, placeholder = 'Start writing...', className = '', minHeight = '120px' }) {
    const t = useT();
    const editor = useEditor({
        extensions: [
            StarterKit.configure({
                heading: { levels: [1, 2, 3] },
            }),
            TextAlign.configure({
                types: ['heading', 'paragraph'],
            }),
            Placeholder.configure({ placeholder: t(placeholder) }),
        ],
        content: value || '',
        onUpdate: ({ editor }) => {
            onChange?.(editor.getHTML());
        },
        editorProps: {
            attributes: {
                class: 'prose prose-sm dark:prose-invert max-w-none focus:outline-none px-3 py-2 min-h-[var(--editor-min-h)]',
                style: `--editor-min-h: ${minHeight}`,
            },
        },
    });

    // Expose the editor instance so callers can insert content at the cursor
    useEffect(() => {
        if (editor && onEditorReady) {
            onEditorReady(editor);
        }
    }, [editor, onEditorReady]);

    // Sync external value changes (e.g., when loading from server)
    useEffect(() => {
        if (editor && value !== undefined && value !== editor.getHTML()) {
            // Only update if the incoming value is different from current content
            // This avoids cursor jump during typing
            const currentHTML = editor.getHTML();
            if (value !== currentHTML) {
                editor.commands.setContent(value || '', false);
            }
        }
    }, [value, editor]);

    if (!editor) {
        return (
            <div className={`border border-gray-300 dark:border-slate-700 rounded-lg bg-gray-50 dark:bg-slate-800 animate-pulse ${className}`} style={{ minHeight }} />
        );
    }

    return (
        <div className={`border border-gray-300 dark:border-slate-700 rounded-lg overflow-hidden bg-white dark:bg-slate-800 ${className}`}>
            {/* Toolbar */}
            <div className="flex flex-wrap items-center gap-0.5 px-2 py-1.5 border-b border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-900/50">
                <ToolbarButton icon={Undo2} onClick={() => editor.chain().focus().undo().run()} disabled={!editor.can().undo()} title={t('Undo')} />
                <ToolbarButton icon={Redo2} onClick={() => editor.chain().focus().redo().run()} disabled={!editor.can().redo()} title={t('Redo')} />

                <Divider />

                <ToolbarButton icon={Heading1} onClick={() => editor.chain().focus().toggleHeading({ level: 1 }).run()} isActive={editor.isActive('heading', { level: 1 })} title={t('Heading 1')} />
                <ToolbarButton icon={Heading2} onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()} isActive={editor.isActive('heading', { level: 2 })} title={t('Heading 2')} />
                <ToolbarButton icon={Heading3} onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()} isActive={editor.isActive('heading', { level: 3 })} title={t('Heading 3')} />

                <Divider />

                <ToolbarButton icon={Bold} onClick={() => editor.chain().focus().toggleBold().run()} isActive={editor.isActive('bold')} title={t('Bold')} />
                <ToolbarButton icon={Italic} onClick={() => editor.chain().focus().toggleItalic().run()} isActive={editor.isActive('italic')} title={t('Italic')} />
                <ToolbarButton icon={Underline} onClick={() => editor.chain().focus().toggleUnderline().run()} isActive={editor.isActive('underline')} title={t('Underline')} />
                <ToolbarButton icon={Strikethrough} onClick={() => editor.chain().focus().toggleStrike().run()} isActive={editor.isActive('strike')} title={t('Strikethrough')} />

                <Divider />

                <ToolbarButton icon={List} onClick={() => editor.chain().focus().toggleBulletList().run()} isActive={editor.isActive('bulletList')} title={t('Bullet List')} />
                <ToolbarButton icon={ListOrdered} onClick={() => editor.chain().focus().toggleOrderedList().run()} isActive={editor.isActive('orderedList')} title={t('Numbered List')} />
                <ToolbarButton icon={Quote} onClick={() => editor.chain().focus().toggleBlockquote().run()} isActive={editor.isActive('blockquote')} title={t('Quote')} />
                <ToolbarButton icon={Minus} onClick={() => editor.chain().focus().setHorizontalRule().run()} title={t('Horizontal Line')} />

                <Divider />

                <ToolbarButton icon={AlignLeft} onClick={() => editor.chain().focus().setTextAlign('left').run()} isActive={editor.isActive({ textAlign: 'left' })} title={t('Align Left')} />
                <ToolbarButton icon={AlignCenter} onClick={() => editor.chain().focus().setTextAlign('center').run()} isActive={editor.isActive({ textAlign: 'center' })} title={t('Align Center')} />
                <ToolbarButton icon={AlignRight} onClick={() => editor.chain().focus().setTextAlign('right').run()} isActive={editor.isActive({ textAlign: 'right' })} title={t('Align Right')} />
                <ToolbarButton icon={AlignJustify} onClick={() => editor.chain().focus().setTextAlign('justify').run()} isActive={editor.isActive({ textAlign: 'justify' })} title={t('Justify')} />

                <Divider />

                <ToolbarButton icon={RemoveFormatting} onClick={() => editor.chain().focus().unsetAllMarks().run()} title={t('Clear Formatting')} />
            </div>

            {/* Editor Content */}
            <EditorContent editor={editor} />
        </div>
    );
}
