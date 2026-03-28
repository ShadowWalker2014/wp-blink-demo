import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl, TextareaControl, Spinner, ExternalLink } from '@wordpress/components';
import { useState, useEffect } from '@wordpress/element';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { collection, title, placeholder, position, systemPrompt, model } = attributes;
    const [collections, setCollections] = useState(null);

    useEffect(() => {
      fetch('/wp-json/blink/v1/rag-collections/')
        .then((r) => r.json())
        .then((data) => {
          const cols = Array.isArray(data) ? data : [];
          if (!cols.includes('default')) cols.unshift('default');
          setCollections(cols);
        })
        .catch(() => setCollections(['default']));
    }, []);

    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #6366f1',
        borderRadius: '12px',
        padding: '24px',
        background: '#faf5ff',
        textAlign: 'center',
      },
    });

    const collectionOptions = collections
      ? [
          { label: '— None (general AI) —', value: '' },
          ...collections.map((c) => ({ label: c, value: c })),
        ]
      : [{ label: 'Loading…', value: collection }];

    const adminUrl = window?.wpApiSettings?.root?.replace('/wp-json/', '/wp-admin/admin.php?page=blink-ai-models') || '#';

    return (
      <>
        <InspectorControls>
          <PanelBody title="Chat Settings" initialOpen>
            <TextControl label="Widget Title" value={title} onChange={(v) => setAttributes({ title: v })} />
            <TextControl label="Input Placeholder" value={placeholder} onChange={(v) => setAttributes({ placeholder: v })} />

            {collections === null ? (
              <div style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '8px 0' }}>
                <Spinner /><span style={{ fontSize: 13, color: '#666' }}>Loading collections…</span>
              </div>
            ) : (
              <SelectControl
                label="Knowledge Base Collection"
                value={collection}
                options={collectionOptions}
                onChange={(v) => setAttributes({ collection: v })}
                help={collection ? `AI answers from the "${collection}" collection.` : 'General AI — no knowledge base.'}
              />
            )}

            <SelectControl
              label="Display Position"
              value={position}
              options={[
                { label: 'Inline (in page flow)', value: 'inline' },
                { label: 'Floating — Bottom Right', value: 'bottom-right' },
                { label: 'Floating — Bottom Left', value: 'bottom-left' },
              ]}
              onChange={(v) => setAttributes({ position: v })}
            />
          </PanelBody>

          <PanelBody title="AI Model" initialOpen={false}>
            <TextControl
              label="Model ID"
              value={model}
              onChange={(v) => setAttributes({ model: v })}
              placeholder="google/gemini-2.0-flash-lite"
              help="Gateway model ID. Leave blank to use the collection default or global setting."
            />
            <p style={{ fontSize: 12, color: '#666', margin: '4px 0 8px' }}>
              Examples: <code>google/gemini-3-flash</code>, <code>anthropic/claude-haiku-4.5</code>,{' '}
              <code>openai/gpt-4.1-mini</code>
            </p>
            <ExternalLink href={adminUrl} style={{ fontSize: 12 }}>
              Browse all available models →
            </ExternalLink>
          </PanelBody>

          <PanelBody title="Advanced" initialOpen={false}>
            <TextareaControl
              label="System Prompt (optional)"
              value={systemPrompt}
              onChange={(v) => setAttributes({ systemPrompt: v })}
              help="Custom AI instructions. E.g. 'You are a friendly support agent for Acme Corp.'"
              rows={3}
            />
          </PanelBody>
        </InspectorControls>

        <div {...blockProps}>
          <div style={{ fontSize: '24px', marginBottom: '8px' }}>💬</div>
          <div style={{ fontWeight: 700, fontSize: '15px', color: '#6366f1' }}>{title || 'AI Chat'}</div>
          <div style={{ fontSize: '13px', color: '#555', marginTop: '6px' }}>
            {collection ? `KB: "${collection}"` : 'General AI'}
            {model ? ` · ${model}` : ''}
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '4px', fontStyle: 'italic' }}>
            {position === 'inline' ? 'Inline widget' : `Floating ${position}`}
          </div>
        </div>
      </>
    );
  },
  save() { return null; },
});
