/*
 * Header bảng dữ liệu dính khi cuộn cả trang xuống và khi cuộn ngang.
 *
 * Bảng nằm trong khung cuộn ngang (overflow-x) nên `position: sticky; top`
 * của <th> chỉ bám theo khung đó, không bám theo trang. Vì vậy dựng một bản
 * sao <thead> đặt `position: fixed` ở mép trên màn hình (ngay dưới thanh
 * header dính của site nhân viên, nếu có), cắt theo bề ngang khung cuộn và
 * dịch theo scrollLeft. Bấm vào bản sao được chuyển về nút thật bên dưới nên
 * sắp xếp cột, chọn cả trang… vẫn chạy.
 */
const TABLE_SELECTOR = 'table.admin-table, table.permission-grid';
const SCROLLER_SELECTOR = '.overflow-x-auto, .overflow-auto, .data-scroll, .data-grid-scroll';
const overlays = new Map();
let framePending = false;

function findScroller(table) {
    for (let node = table.parentElement; node && node !== document.body; node = node.parentElement) {
        if (node.matches(SCROLLER_SELECTOR)) return node;
    }

    return table.parentElement;
}

/** Mép dưới của thanh header đang dính trên cùng (site nhân viên), 0 nếu không có. */
function topOffset() {
    let offset = 0;

    document.querySelectorAll('header.sticky, [data-sticky-top]').forEach((el) => {
        const rect = el.getBoundingClientRect();
        if (rect.height > 0 && rect.top <= 1 && rect.bottom > offset) offset = rect.bottom;
    });

    return offset;
}

function cellAt(head, rowIndex, cellIndex) {
    return head?.rows[rowIndex]?.cells[cellIndex] ?? null;
}

function buildHead(table) {
    const clonedHead = table.tHead.cloneNode(true);

    clonedHead.querySelectorAll('*').forEach((node) => {
        node.removeAttribute('id');
        [...node.attributes].forEach((attr) => {
            if (/^(wire:|x-|@|:)/.test(attr.name)) node.removeAttribute(attr.name);
        });
    });

    // Ô cố định trái (sticky left) không còn khung cuộn để bám trong bản sao:
    // định vị tương đối, độ lệch tính lại mỗi lần cuộn ở updateOverlay().
    [...clonedHead.rows].forEach((row) => {
        [...row.cells].forEach((cell) => {
            cell.style.position = 'relative';
            cell.style.left = '0px';
        });
    });

    return clonedHead;
}

function makeOverlay(table, scroller) {
    if (!table.tHead) return null;

    const wrapper = document.createElement('div');
    wrapper.className = 'data-grid-sticky-header';
    wrapper.setAttribute('aria-hidden', 'true');

    const clonedTable = table.cloneNode(false);
    clonedTable.removeAttribute('id');
    clonedTable.removeAttribute('wire:key');
    clonedTable.style.margin = '0';
    clonedTable.append(buildHead(table));
    wrapper.append(clonedTable);
    document.body.append(wrapper);

    const overlay = { wrapper, clonedTable, table, scroller, sourceMarkup: table.tHead.innerHTML };
    wrapper.addEventListener('click', (event) => forwardClick(overlay, event));

    return overlay;
}

/** Chuyển cú bấm trên bản sao về phần tử tương ứng của header thật. */
function forwardClick(overlay, event) {
    const clonedCell = event.target.closest('th, td');
    const clonedRow = clonedCell?.parentElement;
    if (!clonedCell || !clonedRow) return;

    event.preventDefault();

    const original = cellAt(overlay.table.tHead, clonedRow.sectionRowIndex, clonedCell.cellIndex);
    if (!original) return;

    // Đi lại đúng đường con từ ô sao tới phần tử được bấm, trên ô thật
    const path = [];
    for (let node = event.target; node && node !== clonedCell; node = node.parentElement) {
        path.unshift([...node.parentElement.children].indexOf(node));
    }

    let target = original;
    for (const index of path) target = target?.children[index];

    const clickable = (target ?? original).closest('button, a, input, label, [wire\\:click], [x-on\\:click], [\\@click]')
        ?? original.querySelector('button, a, input, [wire\\:click]');
    clickable?.click();
}

function updateOverlay(overlay, offset) {
    const { wrapper, clonedTable, table, scroller } = overlay;
    if (!table.isConnected || !scroller?.isConnected || !table.tHead) {
        wrapper.remove();
        overlays.delete(table);
        return;
    }

    if (overlay.sourceMarkup !== table.tHead.innerHTML) {
        clonedTable.tHead.replaceWith(buildHead(table));
        overlay.sourceMarkup = table.tHead.innerHTML;
    }

    const headRect = table.tHead.getBoundingClientRect();
    const tableRect = table.getBoundingClientRect();
    const visible = table.offsetParent !== null
        && headRect.top < offset
        && tableRect.bottom > offset + headRect.height + 8;

    wrapper.style.display = visible ? 'block' : 'none';
    if (!visible) return;

    const scrollerRect = scroller.getBoundingClientRect();
    wrapper.style.top = `${offset}px`;
    wrapper.style.left = `${scrollerRect.left + scroller.clientLeft}px`;
    wrapper.style.width = `${scroller.clientWidth}px`;
    clonedTable.style.width = `${table.offsetWidth}px`;
    clonedTable.style.minWidth = `${table.offsetWidth}px`;
    clonedTable.style.transform = `translateX(${tableRect.left - scrollerRect.left - scroller.clientLeft}px)`;

    [...table.tHead.rows].forEach((row, rowIndex) => {
        let natural = 0;

        [...row.cells].forEach((cell, cellIndex) => {
            const cloneCell = cellAt(clonedTable.tHead, rowIndex, cellIndex);
            const rect = cell.getBoundingClientRect();
            if (!cloneCell) return;

            cloneCell.style.width = `${rect.width}px`;
            cloneCell.style.height = `${rect.height}px`;

            // Ô sticky-left đang bị đẩy so với vị trí tự nhiên → dời bản sao y như vậy
            const shift = rect.left - tableRect.left - natural;
            const isSticky = getComputedStyle(cell).position === 'sticky';
            cloneCell.style.left = isSticky ? `${shift}px` : '0px';
            cloneCell.style.zIndex = isSticky ? '3' : '';
            natural += rect.width;
        });
    });
}

function refresh() {
    framePending = false;

    document.querySelectorAll(TABLE_SELECTOR).forEach((table) => {
        if (table.closest('.data-grid-sticky-header')) return;

        const scroller = findScroller(table);
        const current = overlays.get(table);

        if (!current || current.scroller !== scroller) {
            current?.wrapper.remove();
            const next = makeOverlay(table, scroller);
            if (next) overlays.set(table, next);
        }
    });

    const offset = topOffset();
    overlays.forEach((overlay) => updateOverlay(overlay, offset));
}

function scheduleRefresh() {
    if (framePending) return;
    framePending = true;
    window.requestAnimationFrame(refresh);
}

function initialize() {
    document.addEventListener('scroll', scheduleRefresh, { passive: true, capture: true });
    window.addEventListener('resize', scheduleRefresh, { passive: true });

    // Livewire thay nội dung bảng (lọc, sắp xếp, phân trang) → dựng lại bản sao.
    // Bỏ qua thay đổi bên trong chính bản sao để không tự kích vòng lặp.
    new MutationObserver((mutations) => {
        if (mutations.every((m) => m.target.closest?.('.data-grid-sticky-header'))) return;
        scheduleRefresh();
    }).observe(document.body, { childList: true, characterData: true, subtree: true });

    document.addEventListener('livewire:navigated', scheduleRefresh);
    scheduleRefresh();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initialize, { once: true });
} else {
    initialize();
}
