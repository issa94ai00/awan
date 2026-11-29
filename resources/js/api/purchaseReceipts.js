import api from './index';

export const purchaseReceiptsApi = {
    getAll(params) {
        return api.get('/purchase-receipts', { params });
    },

    getById(id) {
        return api.get(`/purchase-receipts/${id}`);
    },

    getPurchaseOrderDetails(purchaseOrderId) {
        return api.get(`/purchase-receipts/purchase-order/${purchaseOrderId}`);
    },

    create(data) {
        return api.post('/purchase-receipts', data);
    },

    update(id, data) {
        return api.put(`/purchase-receipts/${id}`, data);
    },

    delete(id) {
        return api.delete(`/purchase-receipts/${id}`);
    }
};

export const receiptDraftsApi = {
    list() { return api.get('/purchase-receipt-drafts'); },
    get(id) { return api.get(`/purchase-receipt-drafts/${id}`); },
    create(form) { return api.post('/purchase-receipt-drafts', { form }); },
    update(id, form) { return api.put(`/purchase-receipt-drafts/${id}`, { form }); },
    remove(id) { return api.delete(`/purchase-receipt-drafts/${id}`); },
};
