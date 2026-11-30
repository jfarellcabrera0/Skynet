// @vitest-environment happy-dom
import { afterEach, describe, expect, it } from 'vitest';
import { argsFromValues, chatTools, enabledToolsForChat, fieldsFromSchema, setAllEnabled, setEnabled, tools, valuesFromArgs } from './tools.ts';

const schema = {
    type: 'object',
    properties: {
        consulta: { type: 'string', description: 'Qué buscar' },
        limite: { type: 'integer' },
        factor: { type: 'number' },
        aprobar: { type: 'boolean' },
        minutos: { type: 'array', items: { type: 'integer' } },
        parametros: { type: 'object' },
        modo: { type: 'string', enum: ['rapido', 'lento'] },
    },
    required: ['consulta'],
};

afterEach(() => {
    tools.list = [];
    chatTools.disabled = [];
    localStorage.clear();
});

describe('fieldsFromSchema', () => {
    it('maps JSON schema properties to form fields', () => {
        const fields = fieldsFromSchema(schema);

        expect(fields.map((f) => [f.name, f.kind, f.required])).toEqual([
            ['consulta', 'string', true],
            ['limite', 'integer', false],
            ['factor', 'number', false],
            ['aprobar', 'boolean', false],
            ['minutos', 'json', false],
            ['parametros', 'json', false],
            ['modo', 'enum', false],
        ]);
        expect(fields[4].type).toBe('array<integer>');
        expect(fields[6].options).toEqual(['rapido', 'lento']);
        expect(fields.some((f) => f.multiline)).toBe(false);
        expect(fieldsFromSchema({ properties: { body: { type: 'string', description: 'Markdown body of the note' } } })[0].multiline).toBe(true);
    });

    it('handles a schema without properties', () => {
        expect(fieldsFromSchema({ type: 'object' })).toEqual([]);
    });
});

describe('argsFromValues', () => {
    const fields = fieldsFromSchema(schema);

    it('types each value and leaves blanks out', () => {
        const { args, errors } = argsFromValues(fields, {
            consulta: 'MCP',
            limite: '5',
            factor: '1.5',
            aprobar: 'false',
            minutos: '[15, 60]',
            parametros: '',
            modo: 'lento',
        });

        expect(errors).toEqual({});
        expect(args).toEqual({ consulta: 'MCP', limite: 5, factor: 1.5, aprobar: false, minutos: [15, 60], modo: 'lento' });
    });

    it('reports values that do not parse', () => {
        const { args, errors } = argsFromValues(fields, { limite: '2.5', factor: 'x', minutos: '[1,' });

        expect(args).toEqual({});
        expect(Object.keys(errors)).toEqual(['limite', 'factor', 'minutos']);
    });

    it('round-trips through valuesFromArgs', () => {
        const args = { consulta: 'a', limite: 3, aprobar: true, minutos: [1, 2] };

        expect(argsFromValues(fields, valuesFromArgs(fields, args)).args).toEqual(args);
    });
});

describe('chat tool toggles', () => {
    const tool = (name: string) => ({ name, description: '', schema: {}, effect: 'read' as const });

    it('sends no allow-list while every tool is on', () => {
        tools.list = [tool('a'), tool('b')];

        expect(enabledToolsForChat()).toBeUndefined();
    });

    it('sends the enabled names once one is off, and persists the choice', () => {
        tools.list = [tool('a'), tool('b')];
        setEnabled('b', false);

        expect(enabledToolsForChat()).toEqual(['a']);
        expect(JSON.parse(localStorage.getItem('skynet-model-lab:chat-disabled-tools')!)).toEqual(['b']);

        setEnabled('b', true);
        expect(enabledToolsForChat()).toBeUndefined();
    });

    it('sends an empty list when every tool is off', () => {
        tools.list = [tool('a'), tool('b')];
        setAllEnabled(false);

        expect(enabledToolsForChat()).toEqual([]);
    });
});
