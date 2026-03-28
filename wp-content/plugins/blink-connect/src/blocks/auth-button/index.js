import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, SelectControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { label, variant } = attributes;
    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #f59e0b',
        borderRadius: '12px',
        padding: '24px',
        background: '#fffbeb',
        textAlign: 'center',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Auth Settings" initialOpen>
            <TextControl label="Button Label" value={label} onChange={(v) => setAttributes({ label: v })} />
            <SelectControl
              label="Style"
              value={variant}
              options={[
                { label: 'Button', value: 'button' },
                { label: 'Minimal (text link)', value: 'minimal' },
                { label: 'Card (with avatar)', value: 'card' },
              ]}
              onChange={(v) => setAttributes({ variant: v })}
            />
          </PanelBody>
        </InspectorControls>
        <div {...blockProps}>
          <div style={{ fontSize: '28px', marginBottom: '8px' }}>🔐</div>
          <div style={{ fontWeight: 700, fontSize: '16px', color: '#f59e0b' }}>Blink Auth</div>
          <div style={{ fontSize: '13px', color: '#666', marginTop: '4px' }}>
            {label || 'Sign in with Blink'}
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '8px', fontStyle: 'italic' }}>
            Style: {variant}
          </div>
        </div>
      </>
    );
  },
  save() {
    return null;
  },
});
