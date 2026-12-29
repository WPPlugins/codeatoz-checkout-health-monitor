(function (wc, wp) {
	const settings = wc.wcSettings.getSetting('cazchm_mock_data', {});
	if (!settings.label || !settings.restNonce) {
		return;
	}

	wp.apiFetch.use(wp.apiFetch.createNonceMiddleware(settings.restNonce));

	function PaymentContent({ eventRegistration, emitResponse }) {
		const onPaymentSetup = eventRegistration?.onPaymentSetup || eventRegistration?.onPaymentProcessing;
		wp.element.useEffect(() => {
			if (onPaymentSetup && emitResponse) {
				return onPaymentSetup(() => ({
					type: emitResponse.responseTypes.SUCCESS,
					meta: { paymentMethodData: {} },
				}));
			}
			return undefined;
		}, [onPaymentSetup, emitResponse]);

		return wp.element.createElement('p', null, settings.description);
	}

	const content = wp.element.createElement(PaymentContent);
	wc.wcBlocksRegistry.registerPaymentMethod({
		name: 'cazchm_mock',
		label: wp.element.createElement('span', null, settings.label),
		content,
		edit: content,
		canMakePayment: () => true,
		ariaLabel: settings.label,
		supports: { features: ['products'] },
	});
})(window.wc, window.wp);
