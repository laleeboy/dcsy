@echo off
set OLLAMA_CUDA=1
set OLLAMA_NUM_GPU=1
set OLLAMA_GPU_LAYERS=35
ollama run deepseek-coder:6.7b-instruct-q4_K_M --num-ctx 2048
