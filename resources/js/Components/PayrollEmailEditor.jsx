import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { AlignLeft, Bold, Check, Italic, Link2, List, ListOrdered, Redo2, RotateCcw, Type, Underline, Undo2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import SelectCombobox from './SelectCombobox';

const tones = [
    { id: 'paper', label: 'Putih', color: '#ffffff' },
    { id: 'blue', label: 'Biru lembut', color: '#eaf2ff' },
    { id: 'green', label: 'Hijau lembut', color: '#eaf7ee' },
    { id: 'cream', label: 'Krem', color: '#fff7df' },
];

function FormatButton({ icon: Icon, label, active, disabled, onClick }) {
    return <button type="button" className={`mail-composer-tool${active ? ' is-active' : ''}`} aria-label={label} title={label} aria-pressed={active ?? undefined} disabled={disabled} onClick={onClick} onMouseDown={(event) => event.preventDefault()}><Icon size={19} strokeWidth={1.7} /><span>{label}</span></button>;
}

export default function PayrollEmailEditor({ template, tokens, defaultTemplate, onApply, onClose }) {
    const dialog = useRef(null);
    const [draft, setDraft] = useState({ ...defaultTemplate, ...template, button_enabled: Boolean(template.button_enabled) });
    const [font, setFont] = useState('serif');
    const [linkOpen, setLinkOpen] = useState(false);
    const [link, setLink] = useState('');
    const [linkError, setLinkError] = useState('');
    const editor = useEditor({
        extensions: [StarterKit.configure({ heading: false, codeBlock: false, code: false, blockquote: false, horizontalRule: false, strike: false, link: { openOnClick: false } })],
        content: template.body,
        editorProps: { attributes: { 'aria-label': 'Isi pesan email', role: 'textbox', 'aria-multiline': 'true' } },
        onUpdate: ({ editor: current }) => setDraft((value) => ({ ...value, body: current.getHTML() })),
    });
    const formats = useEditorState({ editor, selector: ({ editor: current }) => current ? {
        bold: current.isActive('bold'), italic: current.isActive('italic'), underline: current.isActive('underline'),
        bullet: current.isActive('bulletList'), ordered: current.isActive('orderedList'), link: current.isActive('link'),
        undo: current.can().undo(), redo: current.can().redo(),
    } : {} });
    useEffect(() => {
        const previousFocus = document.activeElement;
        dialog.current?.showModal();
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => { document.body.style.overflow = overflow; previousFocus?.focus?.(); };
    }, []);
    const field = (key, value) => setDraft((current) => ({ ...current, [key]: value }));
    const reset = () => {
        if (!window.confirm('Pulihkan seluruh isi template ke bawaan?')) return;
        setDraft({ ...defaultTemplate });
        editor?.commands.setContent(defaultTemplate.body, { emitUpdate: false });
    };
    const apply = () => { onApply({ ...draft, body: editor?.getHTML() || draft.body }); };
    const wordCount = (editor?.getText() || '').trim().split(/\s+/).filter(Boolean).length;

    return createPortal(<dialog ref={dialog} className="mail-composer" aria-labelledby="mail-composer-title" onCancel={(event) => { event.preventDefault(); onClose(); }}>
        <div className="mail-composer-shell">
            <header className="mail-composer-header">
                <div className="mail-composer-breadcrumb"><span>Template email</span><span aria-hidden="true">/</span><h2 id="mail-composer-title">Slip gaji pegawai</h2></div>
                <div className="mail-composer-history"><button type="button" aria-label="Urungkan" title="Urungkan" disabled={!formats?.undo} onClick={() => editor?.chain().focus().undo().run()}><Undo2 size={18} /></button><button type="button" aria-label="Ulangi perubahan" title="Ulangi perubahan" disabled={!formats?.redo} onClick={() => editor?.chain().focus().redo().run()}><Redo2 size={18} /></button></div>
                <button className="mail-composer-close" type="button" aria-label="Tutup editor tanpa menerapkan" onClick={onClose}><X size={21} /></button>
            </header>
            <div className="mail-composer-layout">
                <main className="mail-composer-workspace">
                    <div className={`mail-composer-paper font-${font}`} style={{ backgroundColor: draft.body_background, color: draft.body_text_color }}>
                        <div className="mail-composer-email-header" style={{ backgroundColor: draft.header_background, color: draft.header_text_color }}><strong>{draft.header_title}</strong>{draft.header_subtitle && <span>{draft.header_subtitle}</span>}</div>
                        <label className="mail-composer-subject"><span>Subjek email</span><textarea rows={2} autoFocus value={draft.subject} maxLength={250} onChange={(event) => field('subject', event.target.value)} placeholder="Tulis subjek email..." /></label>
                        <EditorContent editor={editor} className="mail-composer-content" />
                        <div className="mail-composer-link-preview">{draft.button_enabled && <span style={{ backgroundColor: draft.button_color }}>{draft.button_label || 'Lihat Slip di SIMPEG'}</span>}</div>
                        <div className="mail-composer-signature"><span>Tanda tangan</span><textarea aria-label="Tanda tangan email" rows={3} maxLength={2000} value={draft.signature} onChange={(event) => field('signature', event.target.value)} /></div>
                    </div>
                    <div className="mail-composer-document-meta"><span>{wordCount} kata</span><span>Perubahan diterapkan setelah menekan “Gunakan template”.</span></div>
                </main>
                <aside className="mail-composer-settings" aria-label="Pengaturan editor email">
                    <section className="mail-composer-brand"><h3>Tampilan email</h3><p className="mail-composer-hint">Pengaturan ini tampil pada email yang diterima.</p>
                        <label className="mail-composer-button-label">Judul header<input value={draft.header_title ?? ''} maxLength={120} onChange={(event) => field('header_title', event.target.value)} /></label>
                        <label className="mail-composer-button-label">Subjudul header<input value={draft.header_subtitle ?? ''} maxLength={180} onChange={(event) => field('header_subtitle', event.target.value)} /></label>
                        {[
                            ['header_background', 'Latar header'], ['header_text_color', 'Teks header'], ['button_color', 'Warna tombol'],
                            ['body_background', 'Latar badan email'], ['body_text_color', 'Teks isi email'],
                        ].map(([key, label]) => <label className="mail-composer-color" key={key}><span>{label}</span><input type="color" aria-label={label} value={draft[key]} onChange={(event) => field(key, event.target.value)} /><code>{draft[key]}</code></label>)}
                    </section>
                    <section><h3>Warna latar cepat</h3><div className="mail-composer-tones">{tones.map((item) => <button key={item.id} type="button" style={{ '--paper-tone': item.color }} className={draft.body_background === item.color ? 'is-selected' : ''} aria-label={item.label} aria-pressed={draft.body_background === item.color} onClick={() => field('body_background', item.color)}><span>Aa</span>{draft.body_background === item.color && <Check size={11} />}</button>)}</div><p className="mail-composer-hint">Warna ini diterapkan pada badan email yang diterima.</p></section>
                    <section><h3>Format teks</h3><p className="mail-composer-hint">Pilihan font hanya untuk kenyamanan menulis di editor.</p><div className="mail-composer-font"><Type size={25} aria-hidden="true" /><SelectCombobox id="email-editor-font" label="Font editor" value={font} onChange={setFont} options={[{ value: 'serif', label: 'Serif · Editorial' }, { value: 'sans', label: 'Sans · Modern' }]} required /></div>
                        <div className="mail-composer-tools"><FormatButton icon={Bold} label="Tebal" active={formats?.bold} onClick={() => editor?.chain().focus().toggleBold().run()} /><FormatButton icon={Italic} label="Miring" active={formats?.italic} onClick={() => editor?.chain().focus().toggleItalic().run()} /><FormatButton icon={Underline} label="Garis bawah" active={formats?.underline} onClick={() => editor?.chain().focus().toggleUnderline().run()} /></div>
                    </section>
                    <section><h3>Sisipkan</h3><div className="mail-composer-tools"><FormatButton icon={Link2} label="Tautan" active={formats?.link} onClick={() => { setLink(editor?.getAttributes('link').href || ''); setLinkOpen(!linkOpen); setLinkError(''); }} /><FormatButton icon={List} label="Poin" active={formats?.bullet} onClick={() => editor?.chain().focus().toggleBulletList().run()} /><FormatButton icon={ListOrdered} label="Nomor" active={formats?.ordered} onClick={() => editor?.chain().focus().toggleOrderedList().run()} /></div>
                        {linkOpen && <form className="mail-composer-link-form" onSubmit={(event) => {
                            event.preventDefault();
                            if (!/^https?:\/\/[^\s]+$/i.test(link)) { setLinkError('Masukkan tautan dengan https:// atau http://.'); return; }
                            editor?.chain().focus().extendMarkRange('link').setLink({ href: link }).run(); setLinkOpen(false);
                        }}><label>Alamat tautan<input type="url" value={link} onChange={(event) => setLink(event.target.value)} placeholder="https://..." /></label>{linkError && <p role="alert">{linkError}</p>}<div><button type="submit">Terapkan</button><button type="button" onClick={() => { editor?.chain().focus().unsetLink().run(); setLinkOpen(false); }}>Hapus tautan</button></div></form>}
                        <p className="mail-composer-variable-label">Variabel otomatis</p><div className="mail-composer-variables">{tokens.map((token) => <button key={token} type="button" onMouseDown={(event) => event.preventDefault()} onClick={() => editor?.chain().focus().insertContent(`{{${token}}}`).run()}><span aria-hidden="true">{'{ }'}</span>{token.replaceAll('_', ' ')}</button>)}</div>
                    </section>
                    <section><div className="mail-composer-switch-heading"><h3 id="email-button-toggle-label">Tombol dalam email</h3><button type="button" className="mail-composer-switch" role="switch" aria-checked={Boolean(draft.button_enabled)} aria-labelledby="email-button-toggle-label" aria-describedby="email-button-toggle-hint" onClick={() => field('button_enabled', !draft.button_enabled)}><span /></button></div><p id="email-button-toggle-hint" className="mail-composer-hint">{draft.button_enabled ? 'Aktif · Tombol membuka menu Files di SIMPEG.' : 'Nonaktif · Email dikirim tanpa tombol ke SIMPEG.'}</p>
                        {draft.button_enabled && <label className="mail-composer-button-label">Teks tombol<input value={draft.button_label} maxLength={100} onChange={(event) => field('button_label', event.target.value)} placeholder="Lihat Slip di SIMPEG" /></label>}
                    </section>
                    <button className="mail-composer-reset" type="button" onClick={reset}><RotateCcw size={15} />Pulihkan template bawaan</button>
                </aside>
            </div>
            <footer className="mail-composer-footer"><p><AlignLeft size={15} /> Format pesan mengikuti template email SIMPEG.</p><div><button type="button" className="mail-composer-cancel" onClick={onClose}>Batal</button><button type="button" className="mail-composer-apply" disabled={!draft.header_title?.trim() || !draft.subject.trim() || !editor?.getText().trim() || (draft.button_enabled && !draft.button_label?.trim())} onClick={apply}><Check size={16} />Gunakan template</button></div></footer>
        </div>
    </dialog>, document.body);
}
