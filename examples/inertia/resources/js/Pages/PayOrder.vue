<script setup>
import { nextTick, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'

const props = defineProps({ order: Object, methods: Array, form: Object })
const payment = useForm({ method: props.methods[0]?.key ?? '' })
const providerForm = ref(null)

// Some providers, such as eSewa, are opened by posting a form.
watch(() => props.form, async (form) => {
    if (!form) return
    await nextTick()
    providerForm.value.submit()
})
</script>

<template>
    <h1>Order {{ order.number }}</h1>
    <p>Total: Rs {{ order.total }}</p>

    <p v-if="order.paid">Paid. Thank you.</p>

    <form v-else @submit.prevent="payment.post(`/inertia/orders/${order.id}/pay`)">
        <fieldset>
            <legend>Pay with</legend>
            <label v-for="method in methods" :key="method.key">
                <input v-model="payment.method" type="radio" :value="method.key"> {{ method.label }}
            </label>
        </fieldset>
        <p v-if="payment.errors.method" role="alert">{{ payment.errors.method }}</p>
        <button :disabled="payment.processing">Pay</button>
    </form>

    <form v-if="form" ref="providerForm" method="post" :action="form.url">
        <input v-for="(value, name) in form.fields" :key="name" type="hidden" :name="name" :value="value">
    </form>
</template>
