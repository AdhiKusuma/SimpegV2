export function floatingMenuPosition(rect, contentHeight, viewport) {
    const { width, height, left = 0, top = 0 } = viewport;
    const menuWidth = Math.min(288, width - 24);
    const below = top + height - rect.bottom - 20;
    const above = rect.top - top - 20;
    const showAbove = below < contentHeight && above > below;
    const maxHeight = Math.max(48, Math.min(height - 24, showAbove ? above : below));
    const menuHeight = Math.min(contentHeight, maxHeight);

    return {
        left: Math.max(left + 12, Math.min(rect.right - menuWidth, left + width - menuWidth - 12)),
        top: showAbove ? Math.max(top + 12, rect.top - menuHeight - 8) : Math.min(rect.bottom + 8, top + height - menuHeight - 12),
        width: menuWidth,
        maxWidth: width - 24,
        maxHeight,
    };
}
