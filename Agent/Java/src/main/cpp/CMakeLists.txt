cmake_minimum_required(VERSION 3.20)

if(NOT WIN32)
    message(FATAL_ERROR "RemoteAccessor custom actions can only be built on Windows.")
endif()

project(RemoteAccessorCustomActions LANGUAGES CXX)

add_library(RemoteAccessor.CustomActions SHARED CustomActions.cpp)

target_compile_features(RemoteAccessor.CustomActions PRIVATE cxx_std_17)

target_compile_definitions(
    RemoteAccessor.CustomActions
    PRIVATE
        WIN32
        _WINDOWS
        _USRDLL
        REMOTEACCESOR_CUSTOMACTIONS_EXPORTS
        _WIN32_WINNT=0x0601
        UNICODE
        _UNICODE
)

target_link_libraries(
    RemoteAccessor.CustomActions
    PRIVATE
        Winhttp
        Msi
        Shell32
        Advapi32
)

set_target_properties(
    RemoteAccessor.CustomActions
    PROPERTIES
        OUTPUT_NAME "RemoteAccessor.CustomActions"
)

if(MSVC)
    target_compile_options(RemoteAccessor.CustomActions PRIVATE /permissive- /W3)
    set_property(TARGET RemoteAccessor.CustomActions PROPERTY MSVC_RUNTIME_LIBRARY "MultiThreaded$<$<CONFIG:Debug>:Debug>DLL")
endif()

if(DEFINED REMOTEACCESOR_OUTPUT_DIR)
    set(output_dir "${REMOTEACCESOR_OUTPUT_DIR}")
    foreach(config IN ITEMS Debug Release RelWithDebInfo MinSizeRel)
        set_target_properties(
            RemoteAccessor.CustomActions
            PROPERTIES
                RUNTIME_OUTPUT_DIRECTORY_${config} "${output_dir}"
                LIBRARY_OUTPUT_DIRECTORY_${config} "${output_dir}"
                ARCHIVE_OUTPUT_DIRECTORY_${config} "${output_dir}"
        )
    endforeach()
    set_target_properties(
        RemoteAccessor.CustomActions
        PROPERTIES
            RUNTIME_OUTPUT_DIRECTORY "${output_dir}"
            LIBRARY_OUTPUT_DIRECTORY "${output_dir}"
            ARCHIVE_OUTPUT_DIRECTORY "${output_dir}"
    )
endif()
