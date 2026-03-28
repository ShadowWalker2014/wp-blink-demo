import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { title } = attributes;
    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #6366f1',
        borderRadius: '12px',
        padding: '32px',
        background: '#09090b',
        textAlign: 'center',
        minHeight: '200px',
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        justifyContent: 'center',
        gap: '12px',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Agent Settings" initialOpen>
            <TextControl
              label="Agent Title"
              value={title}
              onChange={(v) => setAttributes({ title: v })}
            />
            <p style={{ fontSize: 12, color: '#888', marginTop: 8 }}>
              Configure models, tools, and system prompt in{' '}
              <strong>Blink Connect → AI Agent</strong>.
            </p>
          </PanelBody>
        </InspectorControls>
        <div {...blockProps}>
          <div style={{ fontSize: '36px' }}>✦</div>
          <div style={{ fontWeight: 700, fontSize: '18px', color: '#fafafa', letterSpacing: '-.02em' }}>
            {title || 'AI Agent'}
          </div>
          <div style={{ fontSize: '13px', color: '#71717a', maxWidth: '400px', lineHeight: 1.5 }}>
            Full-featured AI research agent with web search, image generation, code execution, and persistent chat history.
          </div>
          <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap', justifyContent: 'center', marginTop: '8px' }}>
            {['🔍 Web Search', '🎨 Images', '🎬 Videos', '💻 Code'].map(t => (
              <span key={t} style={{ fontSize: '11px', padding: '3px 10px', borderRadius: '99px', background: 'rgba(99,102,241,.15)', color: '#818cf8', border: '1px solid rgba(99,102,241,.25)' }}>{t}</span>
            ))}
          </div>
        </div>
      </>
    );
  },
  save() { return null; },
});
