{{--
    The Save/Cancel row of an editable dialog (M1). It stays reachable while a long form scrolls:
    - On a phone sheet it is pinned to the bottom of the screen, above the safe area; the modal root's
      scroll padding (sheet:scroll-pb-28) keeps a focused field clear of it, and
      `.modal-body:has([data-sheet-actions])` drops the body padding under it. Buttons share the width.
    - On a tablet or desktop dialog it is a right-aligned row pinned to the bottom of whatever scrolls
      (the form's own box in the leave dialogs, the dialog itself elsewhere): before, a long form put
      Submit below the fold of a box only 60% of the screen tall.
    Put it as the last child of a `sheet:flex-1 sheet:flex sheet:flex-col` form, or directly in the dialog body.
--}}
<div data-sheet-actions {{ $attributes->class([
    'flex justify-end gap-2 pt-4',
    'sheet:mt-auto sheet:sticky sheet:bottom-0 sheet:z-10 sheet:-mx-4 sheet:border-t sheet:border-line-soft sheet:bg-card sheet:px-4 sheet:pt-3 sheet:pb-[max(0.75rem,env(safe-area-inset-bottom))]',
    'dialog:sticky dialog:bottom-0 dialog:z-10 dialog:border-t dialog:border-line-soft dialog:bg-card',
    'sheet:[&>*]:flex-1',
]) }}>
    {{ $slot }}
</div>
