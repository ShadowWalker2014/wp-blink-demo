import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { handle, placeholder } = attributes;
    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #8b5cf6',
        borderRadius: '12px',
        padding: '24px',
        background: '#fdf4ff',
        textAlign: 'center',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Image Settings" initialOpen>
            <TextControl label="Widget Handle" value={handle} onChange={(v) => setAttributes({ handle: v })} help="Links to admin-configured style presets. Use 'default' for no presets." />
            <TextControl label="Placeholder" value={placeholder} onChange={(v) => setAttributes({ placeholder: v })} />
          </PanelBody>
        </InspectorControls>
        <div {...blockProps}>
          <div style={{ fontSize: '28px', marginBottom: '8px' }}>🎨</div>
          <div style={{ fontWeight: 700, fontSize: '16px', color: '#8b5cf6' }}>AI Image Studio</div>
          <div style={{ fontSize: '13px', color: '#666', marginTop: '4px' }}>
            Text-to-image generation + photo editing
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '8px', fontStyle: 'italic' }}>
            Handle: {handle || 'default'}
          </div>
        </div>
      </>
    );
  },
  save() {
    return null;
  },
});
