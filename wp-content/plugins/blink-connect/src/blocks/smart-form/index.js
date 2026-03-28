import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { handle, table, submitText } = attributes;
    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #10b981',
        borderRadius: '12px',
        padding: '24px',
        background: '#ecfdf5',
        textAlign: 'center',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Form Settings" initialOpen>
            <TextControl label="Form Handle" value={handle} onChange={(v) => setAttributes({ handle: v })} help="Links to admin-configured form fields. Configure forms in Blink Connect > Forms." />
            <TextControl label="Database Table" value={table} onChange={(v) => setAttributes({ table: v })} help="Override: save submissions to this Blink DB table." />
            <TextControl label="Submit Button Text" value={submitText} onChange={(v) => setAttributes({ submitText: v })} help="Override the submit button label." />
          </PanelBody>
        </InspectorControls>
        <div {...blockProps}>
          <div style={{ fontSize: '28px', marginBottom: '8px' }}>📝</div>
          <div style={{ fontWeight: 700, fontSize: '16px', color: '#10b981' }}>Smart Form</div>
          <div style={{ fontSize: '13px', color: '#666', marginTop: '4px' }}>
            Database-powered form → Blink DB
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '8px', fontStyle: 'italic' }}>
            Handle: {handle || 'contact'} {table ? `• Table: ${table}` : ''}
          </div>
        </div>
      </>
    );
  },
  save() {
    return null;
  },
});
